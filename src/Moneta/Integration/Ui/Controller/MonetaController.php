<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Moneta\Integration\Ui\Controller;

use Foresi\Identity\Application\OwnerCheck;
use Foresi\Instance\Application\InstanceClock;
use Foresi\Moneta\Application\AccountSync;
use Foresi\Moneta\Application\ConnectMoneta;
use Foresi\Moneta\Application\MonetaAccounts;
use Foresi\Moneta\Application\MonetaConnections;
use Foresi\Moneta\Application\MonetaFailure;
use Foresi\Moneta\Application\MonetaRefused;
use Foresi\Moneta\Domain\ConnectionState;
use Foresi\Moneta\Domain\MonetaAccount;
use Foresi\Moneta\Domain\MonetaConnection;
use Foresi\Moneta\Infrastructure\Mail\MonetaWarningMailer;
use Foresi\Party\Application\FirmBankAccounts;
use Foresi\Party\Domain\FirmBankAccount;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Settings › Connections › MONETA, for the owners of the organisation: the connections with the
 * accounts each token sees, the dialogs that connect a token and replace it, the confirmed
 * disconnect, and the switch that makes an account download its movements. Every write carries the
 * CSRF token of the page. The token itself is read from the one request that brings it and is
 * never put in a page, a flash message or a form that comes back; a refusal says why in words.
 */
final class MonetaController extends AbstractController
{
    public const string ROUTE = MonetaWarningMailer::SETTINGS_ROUTE;
    public const string TOKEN = 'moneta';

    /**
     * The codes of a stored error that are said in words of their own; any other error shows as it
     * was stored. The texts are fixed by Foresi and never hold the token.
     */
    private const array FAILURES = [
        MonetaFailure::REJECTED,
        MonetaFailure::HISTORY_NEEDS_APPROVAL,
        MonetaFailure::RATE_LIMITED,
        MonetaFailure::UNAVAILABLE,
        MonetaFailure::UNEXPECTED,
        'sealing',
        'expired',
    ];

    /** The longest label of a connection (MonetaConnection). */
    private const int MAX_LABEL_LENGTH = 100;

    public function __construct(
        private readonly OwnerCheck $owner,
        private readonly MonetaConnections $connections,
        private readonly MonetaAccounts $accounts,
        private readonly ConnectMoneta $connect,
        private readonly AccountSync $sync,
        private readonly FirmBankAccounts $firmAccounts,
        private readonly TranslatorInterface $translator,
        private readonly CsrfTokenManagerInterface $csrf,
        private readonly InstanceClock $instanceClock,
    ) {
    }

    #[Route('/settings/connections/moneta', name: self::ROUTE, methods: ['GET'])]
    public function index(): Response
    {
        $this->denyUnlessOwner();
        $token = $this->csrf->getToken(self::TOKEN)->getValue();
        $views = array_map(fn (MonetaConnection $connection): array => $this->view($connection, $token), $this->connections->all());

        return $this->render('@Moneta/index.html.twig', ['connections' => $views], $this->unstored());
    }

    #[Route('/settings/connections/moneta/connect', name: 'app_moneta_connect', methods: ['GET', 'POST'])]
    public function connect(Request $request): Response
    {
        $this->denyUnlessOwner();
        $values = ['label' => ''];
        $errors = [];
        if ($request->isMethod('POST')) {
            $this->checkToken($request);
            $values['label'] = trim($request->request->getString('label'));
            $errors = $this->labelErrors($values['label']) + $this->tokenErrors($request);
            if ([] === $errors) {
                try {
                    $connection = $this->connect->connect($values['label'], trim($request->request->getString('token')));
                    $this->addFlash('success', $this->translator->trans('moneta.flash.connected', ['label' => $connection->label()]));

                    return $this->redirectToRoute(self::ROUTE, [], Response::HTTP_SEE_OTHER);
                } catch (MonetaRefused $refused) {
                    $errors = $this->refusal($refused);
                } catch (\InvalidArgumentException) {
                    // A label the domain does not take, such as one with a line break.
                    $errors = ['label' => $this->translator->trans('moneta.error.label')];
                }
            }
        }

        return $this->render('@Moneta/connect.html.twig', ['values' => $values, 'errors' => $errors], new Response(status: [] === $errors ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY));
    }

    #[Route('/settings/connections/moneta/{id}/replace', name: 'app_moneta_replace', requirements: ['id' => Requirement::UUID_V7], methods: ['GET', 'POST'])]
    public function replace(string $id, Request $request): Response
    {
        $this->denyUnlessOwner();
        $connection = $this->connection($id);
        $errors = [];
        if ($request->isMethod('POST')) {
            $this->checkToken($request);
            $errors = $this->tokenErrors($request);
            if ([] === $errors) {
                try {
                    $this->connect->replace($id, trim($request->request->getString('token')));
                    $this->addFlash('success', $this->translator->trans('moneta.flash.replaced', ['label' => $connection->label()]));

                    return $this->redirectToRoute(self::ROUTE, [], Response::HTTP_SEE_OTHER);
                } catch (MonetaRefused $refused) {
                    $errors = $this->refusal($refused);
                }
            }
        }

        return $this->render('@Moneta/replace.html.twig', ['connection' => $connection, 'errors' => $errors], new Response(status: [] === $errors ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY));
    }

    #[Route('/settings/connections/moneta/{id}/disconnect', name: 'app_moneta_disconnect', requirements: ['id' => Requirement::UUID_V7], methods: ['POST'])]
    public function disconnect(string $id, Request $request): RedirectResponse
    {
        $this->denyUnlessOwner();
        $connection = $this->connection($id);
        $this->checkToken($request);
        try {
            $this->connect->disconnect($id);
            $this->addFlash('success', $this->translator->trans('moneta.flash.disconnected', ['label' => $connection->label()]));
        } catch (MonetaRefused $refused) {
            $this->addFlash('error', $this->message($refused));
        }

        return $this->redirectToRoute(self::ROUTE, [], Response::HTTP_SEE_OTHER);
    }

    #[Route('/settings/connections/moneta/accounts/{id}/sync', name: 'app_moneta_account_sync', requirements: ['id' => Requirement::UUID_V7], methods: ['POST'])]
    public function accountSync(string $id, Request $request): RedirectResponse
    {
        $this->denyUnlessOwner();
        $this->checkToken($request);
        try {
            if ('1' === $request->request->getString('sync')) {
                $this->sync->enable($id);
            } else {
                $this->sync->disable($id);
            }
        } catch (MonetaRefused $refused) {
            if ('unknown' === $refused->reason) {
                throw new NotFoundHttpException($refused->getMessage(), $refused);
            }
            $this->addFlash('error', $this->message($refused));
        }

        return $this->redirectToRoute(self::ROUTE, [], Response::HTTP_SEE_OTHER);
    }

    /**
     * What the page shows of one connection and of the accounts its token sees.
     *
     * @return array<string, mixed>
     */
    private function view(MonetaConnection $connection, string $token): array
    {
        $accounts = $this->accounts->ofConnection($connection->id());
        $polled = array_filter(array_map(static fn (MonetaAccount $account): ?\DateTimeImmutable => $account->lastSuccessAt(), $accounts));

        return [
            'id' => $connection->id(),
            'label' => $connection->label(),
            'state' => $this->state($connection->state()),
            'error' => $this->failure($connection->lastError()),
            'expiresAt' => $this->local($connection->expiresAt()),
            'lastPolledAt' => $this->local([] === $polled ? null : max($polled)),
            'replaceUrl' => $this->generateUrl('app_moneta_replace', ['id' => $connection->id()]),
            'disconnectUrl' => $this->generateUrl('app_moneta_disconnect', ['id' => $connection->id()]),
            'confirm' => [
                'title' => $this->translator->trans('moneta.confirm.disconnect.title', ['label' => $connection->label()]),
                'text' => $this->translator->trans('moneta.confirm.disconnect.text'),
                'accept' => $this->translator->trans('moneta.action.disconnect'),
                'cancel' => $this->translator->trans('moneta.cancel'),
            ],
            'columns' => [
                ['key' => 'iban', 'label' => $this->translator->trans('moneta.account.iban')],
                ['key' => 'currency', 'label' => $this->translator->trans('moneta.account.currency')],
                ['key' => 'product', 'label' => $this->translator->trans('moneta.account.product'), 'phone' => false, 'wide' => true],
                ['key' => 'firm_account', 'label' => $this->translator->trans('moneta.account.firm_account')],
                ['key' => 'sync', 'label' => $this->translator->trans('moneta.account.sync')],
            ],
            'rows' => array_map(fn (MonetaAccount $account): array => $this->row($account, $token), $accounts),
        ];
    }

    /**
     * @return array{label: string, tone: string}
     */
    private function state(ConnectionState $state): array
    {
        return [
            'label' => $this->translator->trans('moneta.state.'.$state->value),
            'tone' => ConnectionState::Active === $state ? 'green' : 'red',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function row(MonetaAccount $account, string $token): array
    {
        $iban = $this->grouped($account->iban());
        $firm = $this->firmAccounts->ofIban($account->iban());

        return [
            'id' => $account->id(),
            'label' => $iban,
            'secondary' => $iban.' · '.$account->currency()->code(),
            'alert' => $this->alert($account, $firm),
            'cells' => [
                'iban' => $iban,
                'currency' => $account->currency()->code(),
                'product' => $account->product(),
                'firm_account' => $this->firmCell($account, $firm),
                'sync' => $this->syncCell($account, $firm, $token),
            ],
        ];
    }

    /**
     * @return array<string, mixed>|string
     */
    private function firmCell(MonetaAccount $account, ?FirmBankAccount $firm): array|string
    {
        if (!$firm instanceof FirmBankAccount) {
            // The account is added to the firm in the dialog of Banking, started from this IBAN and currency.
            return ['links' => [[
                'text' => $this->translator->trans('moneta.account.add_to_firm'),
                'href' => $this->generateUrl('app_firm_bank_account_new', ['iban' => $account->iban(), 'currency' => $account->currency()->code()]),
                'opens' => 'dialog',
            ]]];
        }
        $name = '' !== $firm->label() ? $firm->label() : $this->grouped($firm->iban());

        return $firm->isArchived() ? ['text' => $name, 'flag' => ['label' => $this->translator->trans('moneta.account.archived'), 'tone' => 'gray']] : $name;
    }

    /**
     * The switch of an account that may be switched; for one that may not be turned on, a short word
     * with the reason as its hint. One that is on stays a switch, so it can always be turned off.
     *
     * @return array<string, mixed>
     */
    private function syncCell(MonetaAccount $account, ?FirmBankAccount $firm, string $token): array
    {
        $reason = match (true) {
            $account->isUnseen() => 'unseen',
            $account->isSyncEnabled() => null,
            !$firm instanceof FirmBankAccount => 'no_firm_account',
            $firm->isArchived() => 'firm_account_archived',
            default => null,
        };
        if (null !== $reason) {
            return ['icon' => 'minus', 'tone' => 'gray', 'text' => $this->translator->trans('moneta.sync.unavailable'), 'hint' => $this->translator->trans('moneta.sync.reason.'.$reason)];
        }
        $on = $account->isSyncEnabled();

        return ['toggle' => [
            'action' => $this->generateUrl('app_moneta_account_sync', ['id' => $account->id()]),
            'token' => $token,
            'pressed' => $on,
            'label' => $this->translator->trans($on ? 'moneta.sync.turn_off' : 'moneta.sync.turn_on', ['iban' => $this->grouped($account->iban())]),
            'icon' => 'refresh-cw',
            'fields' => ['sync' => $on ? '0' : '1'],
        ]];
    }

    /**
     * Why an account that is switched on downloads nothing: its firm account is gone or archived,
     * or the last read failed. One switched off says nothing.
     *
     * @return array{text: string, column: string}|null
     */
    private function alert(MonetaAccount $account, ?FirmBankAccount $firm): ?array
    {
        if (!$account->isSyncEnabled()) {
            return null;
        }
        $text = match (true) {
            !$firm instanceof FirmBankAccount => $this->translator->trans('moneta.sync.stopped.no_firm_account'),
            $firm->isArchived() => $this->translator->trans('moneta.sync.stopped.firm_account_archived'),
            default => $this->failure($account->lastError()),
        };

        return null === $text ? null : ['text' => $text, 'column' => 'sync'];
    }

    /**
     * A stored error ("code: message") in words: those of its code when it has them, else the message.
     */
    private function failure(?string $stored): ?string
    {
        if (null === $stored || '' === $stored) {
            return null;
        }
        [$code, $message] = str_contains($stored, ': ') ? explode(': ', $stored, 2) : ['', $stored];

        return \in_array($code, self::FAILURES, true) ? $this->translator->trans('moneta.failure.'.$code) : $message;
    }

    /**
     * @return array<string, string>
     */
    private function labelErrors(string $label): array
    {
        if ('' === $label) {
            return ['label' => $this->translator->trans('moneta.error.label_required')];
        }
        if (mb_strlen($label) > self::MAX_LABEL_LENGTH || 1 === preg_match('/[\x00-\x1F\x7F]/', $label)) {
            return ['label' => $this->translator->trans('moneta.error.label')];
        }

        return [];
    }

    /**
     * @return array<string, string>
     */
    private function tokenErrors(Request $request): array
    {
        return '' === trim($request->request->getString('token')) ? ['token' => $this->translator->trans('moneta.error.token_required')] : [];
    }

    /**
     * Why the use case refused, as the field it belongs to or the form: a token the bank refuses is the
     * token's own error, the rest are said above the form. An owner's own refusal is a 403.
     *
     * @return array<string, string>
     */
    private function refusal(MonetaRefused $refused): array
    {
        return match ($refused->reason) {
            'not_owner' => throw new AccessDeniedHttpException('Only the owner connects MONETA.', $refused),
            'unknown' => throw new NotFoundHttpException(previous: $refused),
            'token_rejected' => ['token' => $this->message($refused)],
            default => ['form' => $this->message($refused)],
        };
    }

    private function message(MonetaRefused $refused): string
    {
        return $this->translator->trans('moneta.refused.'.$refused->reason);
    }

    private function connection(string $id): MonetaConnection
    {
        try {
            return $this->connections->get($id);
        } catch (\DomainException) {
            throw new NotFoundHttpException();
        }
    }

    /**
     * An instant in the zone of the instance, the zone the mails and notices give its day in. The
     * stored value is the wall clock of UTC, whatever zone the reader gives it.
     */
    private function local(?\DateTimeImmutable $stored): ?\DateTimeImmutable
    {
        if (!$stored instanceof \DateTimeImmutable) {
            return null;
        }

        return new \DateTimeImmutable($stored->format('Y-m-d H:i:s'), new \DateTimeZone('UTC'))->setTimezone($this->instanceClock->timezone());
    }

    private function grouped(string $iban): string
    {
        return trim(chunk_split($iban, 4, ' '));
    }

    /**
     * The page carries the CSRF token of its forms, so neither the browser nor anything between keeps it.
     */
    private function unstored(): Response
    {
        $response = new Response();
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }

    private function denyUnlessOwner(): void
    {
        if (!$this->owner->isOwner()) {
            throw new AccessDeniedHttpException('Only the owner manages the MONETA connections.');
        }
    }

    private function checkToken(Request $request): void
    {
        if (!$this->isCsrfTokenValid(self::TOKEN, $request->request->getString('_token'))) {
            throw new AccessDeniedHttpException('Invalid CSRF token.');
        }
    }
}
