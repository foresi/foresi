<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Banking\Integration\Ui\Controller;

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Foresi\Banking\Application\AddressRefusal;
use Foresi\Banking\Application\AddressRefused;
use Foresi\Banking\Application\BankFeedPurpose;
use Foresi\Banking\Application\BankFeeds;
use Foresi\Banking\Application\BankingCountries;
use Foresi\Banking\Application\ChangePairing;
use Foresi\Banking\Application\FirmPairingRules;
use Foresi\Banking\Application\GenerateAddress;
use Foresi\Banking\Application\PaymentPairing;
use Foresi\Banking\Application\TrustCheck;
use Foresi\Banking\Application\TrustChecks;
use Foresi\Banking\Application\View\FirmBankAccountLists;
use Foresi\Banking\Contract\MovementTrust;
use Foresi\Banking\Domain\BankFeed;
use Foresi\Banking\Infrastructure\Column\FirmBankAccountRow;
use Foresi\Banking\Integration\Ui\Column\FirmBankAccountColumns;
use Foresi\Identity\Application\OwnerCheck;
use Foresi\Mail\Contract\AddressIssuer;
use Foresi\Mail\Contract\AddressUnavailable;
use Foresi\Party\Application\BankAccountRefusal;
use Foresi\Party\Application\BankAccountRefused;
use Foresi\Party\Application\FirmBankAccounts;
use Foresi\Party\Application\InstanceFirm;
use Foresi\Party\Application\ManageFirmBankAccounts;
use Foresi\Party\Application\UnknownFirmBankAccount;
use Foresi\Party\Contract\BankAccountUsage;
use Foresi\Party\Domain\FirmBankAccount;
use Foresi\Party\Domain\Iban;
use Foresi\Party\Domain\InvalidIban;
use Foresi\Party\Domain\LegalEntity;
use Foresi\Shared\Application\View\ListSlot;
use Foresi\Shared\Domain\Currencies;
use Foresi\Shared\Domain\Currency;
use Foresi\Shared\Infrastructure\View\FilterSheet;
use Foresi\Ui\Contract\ListTables;
use Foresi\Ui\Contract\Opens;
use Foresi\Ui\Contract\WorkingState;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The bank settings of a firm, for the owner, as one more tab of the firm: its
 * bank accounts, and how payments pair with invoices, with the inbound address
 * of each account. Adding and editing an account, and the setup steps of an
 * address, are dialogs over the tab; the same URLs are pages of their own. An
 * unknown firm or account answers 404. The address is shown only to the owner
 * and never logged.
 */
final class FirmBankController extends AbstractController
{
    public const string ACCOUNT_TOKEN = 'firm_bank_account';
    public const string ACTION_TOKEN = 'firm_bank_action';
    public const string PAIRING_TOKEN = 'firm_bank_pairing';
    public const string ADDRESS_TOKEN = 'firm_bank_address';
    /** The setup guide; it lives with the code, so a self-hosted server links to the same text. */
    public const string GUIDE = 'https://github.com/foresi/foresi/blob/main/docs/bank-pairing.md';

    private const string ACCOUNTS = 'accounts';
    private const string PAIRING = 'pairing';

    public function __construct(
        private readonly InstanceFirm $instanceFirm,
        private readonly FirmBankAccounts $accounts,
        private readonly ManageFirmBankAccounts $manage,
        private readonly BankAccountUsage $usage,
        private readonly BankFeeds $feeds,
        private readonly GenerateAddress $generate,
        private readonly AddressIssuer $addresses,
        private readonly FirmPairingRules $pairing,
        private readonly ChangePairing $changePairing,
        private readonly PaymentPairing $payments,
        private readonly BankingCountries $countries,
        private readonly OwnerCheck $owner,
        private readonly TranslatorInterface $translator,
        private readonly TrustChecks $checks,
        private readonly FirmBankAccountLists $lists,
        private readonly ListTables $listTable,
        private readonly FilterSheet $filterSheet,
    ) {
    }

    #[Route('/settings/firm/bank', name: 'app_firm_bank', methods: ['GET'])]
    public function settings(Request $request): Response
    {
        $this->denyUnlessOwner();
        $firm = $this->firm();
        $tab = self::PAIRING === $request->query->getString('tab') ? self::PAIRING : self::ACCOUNTS;
        $all = $this->accounts->all(withArchived: true);
        $feeds = $this->feeds->ofAccounts(array_map(static fn (FirmBankAccount $account): string => $account->id(), $all));
        $rules = $this->pairing->get();
        $url = $this->generateUrl('app_firm_bank');
        $slot = ListSlot::first($request->query->all());
        $list = $this->lists->list();
        $accounts = null;
        if (self::ACCOUNTS === $tab) {
            // The builder's rows (spec D11) become the list's working filter, in its address.
            $built = $this->listTable->built($slot, $list);
            if (null !== $built) {
                return $this->redirectToRoute('app_firm_bank', $built, Response::HTTP_SEE_OTHER);
            }
            $records = array_map(fn (FirmBankAccount $account): FirmBankAccountRow => new FirmBankAccountRow($account, $this->name($firm, $account), $this->grouped($account->iban()), $feeds[$account->id()] ?? null), $all);
            $page = $this->listTable->of($slot, $list, FirmBankAccountColumns::LIST, 'app_firm_bank', 'firm-bank-accounts', $records, $this->row(...), $this->valueOf(...), static fn (FirmBankAccountRow $row): string => $row->name.' '.$row->iban, $this->translator->trans('bank.account.search'));
            $accounts = $page->with($this->filterSheet->of($list, $page->shown, $page->href, pinned: $page->pinned, slot: $slot));
        }
        // The switches of pairing mean something only when a module pays documents from movements (Invoicing);
        // without one the second tab holds the addresses for bank e-mail alone.
        $pairs = $this->payments->isAvailable();

        return $this->render('@Banking/firm/bank.html.twig', parameters: [
            'firm' => $firm,
            'tab' => $tab,
            'tabs' => [
                ['label' => $this->translator->trans('bank.account.tab.accounts'), 'href' => $url, 'active' => self::ACCOUNTS === $tab],
                ['label' => $this->translator->trans($pairs ? 'bank.account.tab.pairing' : 'bank.account.tab.addresses'), 'href' => $url.'?tab='.self::PAIRING, 'active' => self::PAIRING === $tab],
            ],
            'hasAccounts' => [] !== $all,
            'accounts' => $accounts,
            'feeds' => array_map(fn (FirmBankAccount $account): array => $this->feedView($firm, $account, $feeds[$account->id()] ?? null), array_values(array_filter($all, static fn (FirmBankAccount $account): bool => !$account->isArchived()))),
            'pairs' => $pairs,
            'autoPairing' => $rules->autoPairing,
            'smallDifference' => $rules->smallDifference,
            'unavailable' => $this->unavailable(),
            'newUrl' => $this->generateUrl('app_firm_bank_account_new'),
            'pairingAction' => $this->generateUrl('app_firm_bank_pairing'),
            'cancel' => $this->generateUrl('app_firm'),
        ], response: self::PAIRING === $tab ? $this->unstored() : null);
    }

    #[Route('/settings/firm/bank/accounts/new', name: 'app_firm_bank_account_new', methods: ['GET', 'POST'])]
    public function new(Request $request): Response
    {
        $this->denyUnlessOwner();
        $firm = $this->firm();
        $first = [] === $this->accounts->all();
        $values = ['number' => '', 'currency' => Currency::of('CZK')->code(), 'label' => '', 'primary' => $first ? '1' : ''];
        if (!$request->isMethod('POST')) {
            return $this->accountForm($firm, null, $this->prefilled($request) + $values, [], Response::HTTP_OK);
        }

        $this->checkToken($request, self::ACCOUNT_TOKEN);
        $values = [
            'number' => trim($request->request->getString('number')),
            'currency' => $request->request->getString('currency'),
            'label' => trim($request->request->getString('label')),
            'primary' => '1' === $request->request->getString('primary') ? '1' : '',
        ];
        $errors = $this->labelErrors($values['label']);
        if ('' === $values['number']) {
            $errors['number'] = 'bank.account.error.number_required';
        }
        if ([] !== $errors) {
            return $this->accountForm($firm, null, $values, $errors, Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        try {
            $account = $this->manage->open($values['number'], $values['currency'], $values['label'], '1' === $values['primary']);
        } catch (BankAccountRefused $refused) {
            return $this->accountForm($firm, null, $values, $this->refusal($refused), Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (UniqueConstraintViolationException) {
            // Another request stored the same account, or a primary one, meanwhile.
            return $this->accountForm($firm, null, $values, ['form' => 'bank.account.error.save_failed'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        $this->addFlash('success', $this->translator->trans('bank.account.flash.created', ['name' => $this->name($firm, $account)]));

        return $this->redirectToRoute('app_firm_bank');
    }

    #[Route('/settings/firm/bank/accounts/{account}/edit', name: 'app_firm_bank_account_edit', requirements: ['account' => Requirement::UUID_V7], methods: ['GET', 'POST'])]
    public function edit(string $account, Request $request): Response
    {
        $this->denyUnlessOwner();
        $firm = $this->firm();
        $stored = $this->account($account);
        $values = ['number' => $stored->iban(), 'currency' => $stored->currency()->code(), 'label' => $stored->label(), 'primary' => $stored->isPrimary() ? '1' : ''];
        if (!$request->isMethod('POST')) {
            return $this->accountForm($firm, $stored, $values, [], Response::HTTP_OK);
        }

        $this->checkToken($request, self::ACCOUNT_TOKEN);
        // The IBAN is the account itself: whatever is posted for it is not read.
        $locked = $this->usage->hasMovements($stored->id());
        $values['currency'] = $locked ? $stored->currency()->code() : $request->request->getString('currency');
        $values['label'] = trim($request->request->getString('label'));
        $values['primary'] = $stored->isPrimary() || '1' === $request->request->getString('primary') ? '1' : '';
        $errors = $this->labelErrors($values['label']);
        if ([] !== $errors) {
            return $this->accountForm($firm, $stored, $values, $errors, Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        try {
            $changed = $this->manage->change($stored->id(), $values['label'], $values['currency'], '1' === $values['primary']);
        } catch (BankAccountRefused $refused) {
            return $this->accountForm($firm, $stored, $values, $this->refusal($refused), Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        $this->addFlash('success', $this->translator->trans('bank.account.flash.updated', ['name' => $this->name($firm, $changed)]));

        return $this->redirectToRoute('app_firm_bank');
    }

    #[Route('/settings/firm/bank/accounts/{account}/primary', name: 'app_firm_bank_account_primary', requirements: ['account' => Requirement::UUID_V7], methods: ['POST'])]
    public function primary(string $account, Request $request): RedirectResponse
    {
        $this->denyUnlessOwner();
        $firm = $this->firm();
        $stored = $this->account($account);
        $this->checkToken($request, self::ACTION_TOKEN);
        try {
            $this->manage->change($stored->id(), $stored->label(), $stored->currency()->code(), true);
            $this->addFlash('success', $this->translator->trans('bank.account.flash.primary', ['name' => $this->name($firm, $stored)]));
        } catch (BankAccountRefused $refused) {
            $this->addFlash('error', $this->translator->trans($refused->getMessage()));
        }

        return $this->redirectToRoute('app_firm_bank');
    }

    #[Route('/settings/firm/bank/accounts/{account}/archive', name: 'app_firm_bank_account_archive', requirements: ['account' => Requirement::UUID_V7], methods: ['POST'])]
    public function archive(string $account, Request $request): RedirectResponse
    {
        $this->denyUnlessOwner();
        $firm = $this->firm();
        $stored = $this->account($account);
        $this->checkToken($request, self::ACTION_TOKEN);
        $this->manage->archive($stored->id());
        $this->addFlash('success', $this->translator->trans('bank.account.flash.archived', ['name' => $this->name($firm, $stored)]));

        return $this->redirectToRoute('app_firm_bank');
    }

    #[Route('/settings/firm/bank/accounts/{account}/restore', name: 'app_firm_bank_account_restore', requirements: ['account' => Requirement::UUID_V7], methods: ['POST'])]
    public function restore(string $account, Request $request): RedirectResponse
    {
        $this->denyUnlessOwner();
        $firm = $this->firm();
        $stored = $this->account($account);
        $this->checkToken($request, self::ACTION_TOKEN);
        $this->manage->restore($stored->id());
        $this->addFlash('success', $this->translator->trans('bank.account.flash.restored', ['name' => $this->name($firm, $stored)]));

        return $this->redirectToRoute('app_firm_bank');
    }

    /**
     * GET: the address of the account with the steps that set the bank up. POST:
     * a new address, which replaces the old one at once; it is shown on the tab.
     */
    #[Route('/settings/firm/bank/accounts/{account}/address', name: 'app_firm_bank_address', requirements: ['account' => Requirement::UUID_V7], methods: ['GET', 'POST'])]
    public function address(string $account, Request $request): Response
    {
        $this->denyUnlessOwner();
        $firm = $this->firm();
        $stored = $this->account($account);
        if (!$request->isMethod('POST')) {
            return $this->render('@Banking/firm/address.html.twig', [
                'firm' => $firm,
                'account' => $this->feedView($firm, $stored, $this->feeds->ofAccount($stored->id())),
                'unavailable' => $this->unavailable(),
                'guide' => self::GUIDE,
                'cancel' => $this->generateUrl('app_firm_bank', ['tab' => self::PAIRING]),
            ], $this->unstored());
        }

        $this->checkToken($request, self::ADDRESS_TOKEN);
        $back = $this->redirectToRoute('app_firm_bank', ['tab' => self::PAIRING]);
        try {
            $this->generate->generate($stored->id());
        } catch (AddressRefused $refused) {
            $this->addFlash('error', $this->translator->trans($refused->getMessage()));

            return $back;
        } catch (UniqueConstraintViolationException) {
            // Another request gave the account its address meanwhile; that one stands.
            $this->addFlash('error', $this->translator->trans('bank.account.address.refused.conflict'));

            return $back;
        }
        $this->addFlash('success', $this->translator->trans('bank.account.address.flash.generated', ['name' => $this->name($firm, $stored)]));

        return $back;
    }

    #[Route('/settings/firm/bank/pairing', name: 'app_firm_bank_pairing', methods: ['POST'])]
    public function pairing(Request $request): RedirectResponse
    {
        $this->denyUnlessOwner();
        if (!$this->payments->isAvailable()) {
            throw $this->createNotFoundException('No module pairs movements, so there are no switches of pairing.');
        }
        // Before the first-run setup there is no firm to set the switches of.
        $this->firm();
        $this->checkToken($request, self::PAIRING_TOKEN);
        try {
            $this->changePairing->change('1' === $request->request->getString('autoPairing'), '1' === $request->request->getString('smallDifference'));
        } catch (UniqueConstraintViolationException) {
            // Another request stored the first switches meanwhile.
            $this->addFlash('error', $this->translator->trans('bank.account.pairing.save_failed'));

            return $this->redirectToRoute('app_firm_bank', ['tab' => self::PAIRING]);
        }
        $this->addFlash('success', $this->translator->trans('bank.account.pairing.saved'));

        return $this->redirectToRoute('app_firm_bank', ['tab' => self::PAIRING]);
    }

    /**
     * @param array<string, string> $values
     * @param array<string, string> $errors field => translation key
     */
    private function accountForm(LegalEntity $firm, ?FirmBankAccount $account, array $values, array $errors, int $status): Response
    {
        $locked = $account instanceof FirmBankAccount && $this->usage->hasMovements($account->id());

        return $this->render('@Banking/firm/account.html.twig', [
            'firm' => $firm,
            'account' => $account,
            'values' => $values,
            'errors' => array_map(fn (string $key): string => $this->translator->trans($key), $errors),
            'currencies' => Currencies::choices(),
            'currencyLocked' => $locked,
            'domestic' => $account instanceof FirmBankAccount ? $this->domestic($firm, $account->iban()) : null,
            'iban' => $account instanceof FirmBankAccount ? $this->grouped($account->iban()) : null,
            'action' => $account instanceof FirmBankAccount
                ? $this->generateUrl('app_firm_bank_account_edit', ['account' => $account->id()])
                : $this->generateUrl('app_firm_bank_account_new'),
            'cancel' => $this->generateUrl('app_firm_bank'),
        ], new Response(status: $status));
    }

    /**
     * @return array<string, mixed>
     */
    private function row(FirmBankAccountRow $row, WorkingState $working): array
    {
        $account = $row->account;
        $ids = ['account' => $account->id()];
        $name = $row->name;
        $actions = [];
        if (!$account->isArchived()) {
            $actions[] = ['label' => $this->translator->trans('bank.account.action.edit'), 'href' => $this->generateUrl('app_firm_bank_account_edit', $ids), 'method' => 'GET', 'icon' => 'pencil', 'dialog' => true];
            if (!$account->isPrimary()) {
                $actions[] = ['label' => $this->translator->trans('bank.account.action.primary'), 'href' => $this->generateUrl('app_firm_bank_account_primary', $ids), 'method' => 'POST'];
            }
            $actions[] = ['label' => $this->translator->trans('bank.account.action.address'), 'href' => $this->generateUrl('app_firm_bank_address', $ids), 'method' => 'GET', 'dialog' => true];
            $actions[] = ['label' => $this->translator->trans('bank.account.action.archive'), 'href' => $this->generateUrl('app_firm_bank_account_archive', $ids), 'method' => 'POST', 'confirm' => [
                'title' => $this->translator->trans('bank.account.confirm.archive', ['name' => $name]),
                'text' => $this->translator->trans('bank.account.confirm.archive_text'),
                'accept' => $this->translator->trans('bank.account.confirm.archive_accept'),
                'cancel' => $this->translator->trans('bank.account.confirm.archive_cancel'),
                'tone' => 'danger',
            ]];
        } else {
            $actions[] = ['label' => $this->translator->trans('bank.account.action.restore'), 'href' => $this->generateUrl('app_firm_bank_account_restore', $ids), 'method' => 'POST', 'icon' => 'archive-restore'];
        }

        return [
            'id' => $account->id(),
            // An account is a small record: it opens in a modal over the list (docs/design/overlays.md).
            'href' => $account->isArchived() ? null : $this->generateUrl('app_firm_bank_account_edit', $ids),
            'opens' => Opens::DIALOG,
            'label' => $name,
            'cells' => $working->display->cells($row),
            // On a phone the IBAN and the currency go under the name.
            'secondary' => $row->iban.' · '.$account->currency()->code(),
            'actions' => $actions,
        ];
    }

    /**
     * The value of a field of the list on an account, as RowConditions compares it.
     */
    private function valueOf(FirmBankAccountRow $row, string $field): mixed
    {
        return match ($field) {
            FirmBankAccountLists::NAME => $row->name,
            FirmBankAccountLists::IBAN => $row->account->iban(),
            FirmBankAccountLists::ARCHIVED => $row->account->isArchived(),
            default => null,
        };
    }

    /**
     * What the pairing tab and the address dialog show of one account. The
     * address is opened from its sealed copy only here, for the owner.
     *
     * @return array{id: string, name: string, hasFeed: bool, address: ?string, lastReceivedAt: ?\DateTimeImmutable, check: array{channel: string, authserv: ?string, server: string, verdict: string}|null, url: string, archived: bool}
     */
    private function feedView(LegalEntity $firm, FirmBankAccount $account, ?BankFeed $feed): array
    {
        $address = null;
        if ($feed instanceof BankFeed) {
            try {
                $address = $this->feeds->revealAddress($feed);
            } catch (AddressRefused) {
                // The server lost its template or key: the address cannot be shown, only replaced.
            }
        }

        return [
            'id' => $account->id(),
            'name' => $this->name($firm, $account),
            'hasFeed' => $feed instanceof BankFeed,
            'address' => $address,
            'lastReceivedAt' => $feed?->lastReceivedAt(),
            'check' => $feed instanceof BankFeed ? $this->checkView($this->checks->lastOf($feed->id())) : null,
            'url' => $this->generateUrl('app_firm_bank_address', ['account' => $account->id()]),
            'archived' => $account->isArchived(),
        ];
    }

    /**
     * Whose results the last message carried on top, and what Foresi made of it,
     * for the owner setting up trust: the authserv-id, never anything else of it.
     *
     * @return array{channel: string, authserv: ?string, server: string, verdict: string}|null
     */
    private function checkView(?TrustCheck $check): ?array
    {
        if (!$check instanceof TrustCheck) {
            return null;
        }

        return [
            'channel' => $this->translator->trans('bank.account.address.check.channel.'.$check->channel),
            'authserv' => $check->authservId,
            'server' => $this->translator->trans(null === $check->authservId ? 'bank.account.address.check.no_header' : ($check->trusted ? 'bank.account.address.check.trusted' : 'bank.account.address.check.untrusted')),
            'verdict' => $check->trust instanceof MovementTrust
                ? $this->translator->trans('bank.message.trust.'.$check->trust->value).(null === $check->basis ? '' : ' ('.$check->basis.')')
                : $this->translator->trans('bank.account.address.check.pending'),
        ];
    }

    /**
     * Why no address can be generated on this server, as a translated line; null when it can.
     */
    private function unavailable(): ?string
    {
        return match ($this->addresses->unavailable(BankFeedPurpose::KEY)) {
            AddressUnavailable::NotConfigured => $this->translator->trans('bank.account.address.refused.'.AddressRefusal::NotConfigured->value),
            AddressUnavailable::NoKey => $this->translator->trans('bank.account.address.refused.'.AddressRefusal::NoKey->value),
            null => null,
        };
    }

    /**
     * The label, or the account number when there is none.
     */
    private function name(LegalEntity $firm, FirmBankAccount $account): string
    {
        return '' !== $account->label() ? $account->label() : ($this->domestic($firm, $account->iban()) ?? $this->grouped($account->iban()));
    }

    private function domestic(LegalEntity $firm, string $iban): ?string
    {
        return $this->countries->for($firm->address()->countryCode)?->domesticAccount($iban);
    }

    private function grouped(string $iban): string
    {
        return trim(chunk_split($iban, 4, ' '));
    }

    /**
     * The IBAN and the currency a link may give the form to start from, such as a bank account another
     * module has seen: only a valid IBAN and a known currency are taken, the rest is left to the person.
     *
     * @return array<string, string>
     */
    private function prefilled(Request $request): array
    {
        $values = [];
        try {
            $values['number'] = Iban::fromString($request->query->getString('iban'))->toString();
        } catch (InvalidIban) {
            // Not an IBAN: the field stays empty.
        }
        $currency = strtoupper(trim($request->query->getString('currency')));
        if (isset(Currencies::choices()[$currency])) {
            $values['currency'] = $currency;
        }

        return $values;
    }

    /**
     * @return array<string, string>
     */
    private function labelErrors(string $label): array
    {
        return mb_strlen($label) > FirmBankAccount::MAX_LABEL_LENGTH ? ['label' => 'bank.account.error.label'] : [];
    }

    /**
     * @return array<string, string>
     */
    private function refusal(BankAccountRefused $refused): array
    {
        $field = match ($refused->reason) {
            BankAccountRefusal::InvalidIban, BankAccountRefusal::Duplicate => 'number',
            BankAccountRefusal::UnknownCurrency, BankAccountRefusal::CurrencyLocked => 'currency',
            BankAccountRefusal::ArchivedPrimary => 'primary',
            // The page lets only the owner in, and the use case checks again.
            BankAccountRefusal::OwnerOnly => throw new AccessDeniedHttpException('Only the owner manages firms.', $refused),
        };

        return [$field => $refused->key()];
    }

    /**
     * The firm of this instance; before the first-run setup there is none to set up.
     */
    private function firm(): LegalEntity
    {
        return $this->instanceFirm->find() ?? throw new NotFoundHttpException();
    }

    /**
     * An account of the firm; an unknown one is not found.
     */
    private function account(string $id): FirmBankAccount
    {
        try {
            $account = $this->accounts->get($id);
        } catch (UnknownFirmBankAccount) {
            throw new NotFoundHttpException();
        }

        return $account;
    }

    /**
     * For a page that shows an inbound address: who knows it can send payment mail
     * in, so neither the browser nor anything between keeps a copy.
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
            throw new AccessDeniedHttpException('Only the owner manages firms.');
        }
    }

    private function checkToken(Request $request, string $id): void
    {
        if (!$this->isCsrfTokenValid($id, $request->request->getString('_token'))) {
            throw new AccessDeniedHttpException('Invalid CSRF token.');
        }
    }
}
