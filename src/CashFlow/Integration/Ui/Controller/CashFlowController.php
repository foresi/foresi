<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\CashFlow\Integration\Ui\Controller;

use Foresi\CashFlow\Application\BalanceWrites;
use Foresi\CashFlow\Application\CashFlowAccess;
use Foresi\CashFlow\Application\CashFlowRefused;
use Foresi\CashFlow\Application\ClearExpectedDateInput;
use Foresi\CashFlow\Application\Forecast;
use Foresi\CashFlow\Application\ForecastLine;
use Foresi\CashFlow\Application\RecordCheckpointInput;
use Foresi\CashFlow\Application\SetExpectedDateInput;
use Foresi\CashFlow\Application\SetMinimumBalanceInput;
use Foresi\CashFlow\Application\SetUnbilledTimeDefaultInput;
use Foresi\CashFlow\Application\View\ForecastLists;
use Foresi\CashFlow\Contract\FlowCategory;
use Foresi\CashFlow\Contract\FlowDirection;
use Foresi\CashFlow\Contract\FlowFlag;
use Foresi\CashFlow\Contract\UnbilledTimeDefault;
use Foresi\CashFlow\Infrastructure\Screen\ExpectedDocumentsScreen;
use Foresi\CashFlow\Infrastructure\Screen\ForecastScreen;
use Foresi\CashFlow\Integration\Ui\Screen\ForecastTable;
use Foresi\Instance\Application\InstanceClock;
use Foresi\Party\Domain\FirmBankAccount;
use Foresi\Shared\Contract\RefusalKind;
use Foresi\Shared\Domain\Money;
use Foresi\Shared\Domain\MoneyFormat;
use Foresi\Shared\Infrastructure\Http\TypedNumber;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Exception\RouteNotFoundException;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The Cash flow page under Money: how much money the firm will have, the
 * figures Float and QuickBooks lead with, and the periods as a table whose
 * cells open their items in the sheet. Entering a balance and the minimum
 * balance are small dialogs over it (docs/design/overlays.md). Only the
 * owners and members of the organisation see it.
 */
final class CashFlowController extends AbstractController
{
    public const string ROUTE = 'app_cash_flow';
    public const string BALANCE_TOKEN = 'cash_flow_balance';
    public const string MINIMUM_TOKEN = 'cash_flow_minimum';
    public const string EXPECTED_TOKEN = 'cash_flow_expected';
    public const string UNBILLED_TIME_TOKEN = 'cash_flow_unbilled_time';

    public function __construct(
        private readonly ForecastScreen $screen,
        private readonly ForecastTable $table,
        private readonly ExpectedDocumentsScreen $documents,
        private readonly BalanceWrites $balances,
        private readonly CashFlowAccess $access,
        private readonly InstanceClock $clock,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route('/cash-flow', name: self::ROUTE, methods: ['GET'])]
    public function index(Request $request): Response
    {
        // The builder's rows (saved views D11) become the page's filter, in its address.
        $built = $this->table->built($request);
        if (null !== $built) {
            return $this->redirectToRoute(self::ROUTE, $built, Response::HTTP_SEE_OTHER);
        }
        try {
            [$forecast, $table] = $this->table->of($request);
        } catch (CashFlowRefused $refused) {
            $this->denyIfForbidden($refused);

            return $this->render('@CashFlow/index.html.twig', ['noFirm' => true]);
        }

        return $this->render('@CashFlow/index.html.twig', [
            'noFirm' => false,
            'noAccount' => [] === $forecast->accounts,
            // The accounts are added on the bank tab of Banking; without it the page only says so.
            'bankUrl' => [] === $forecast->accounts ? $this->bankUrl() : null,
            'empty' => !$forecast->isFiltered() && $this->screen->isEmpty($forecast),
            'noMatch' => $forecast->isFiltered() && !$this->screen->hasFlows($forecast),
            'kpis' => $this->screen->kpis($forecast),
            'alert' => $this->screen->alert($forecast),
            'table' => $table,
            'chart' => $this->screen->chart($forecast),
        ]);
    }

    #[Route('/cash-flow/items', name: 'app_cash_flow_items', methods: ['GET'])]
    public function items(Request $request): Response
    {
        $key = $request->query->getString('period');
        $filter = $this->table->filter($request);
        $forecast = $this->forecastOrNull(ForecastScreen::viewOf($key), ForecastLists::certainties($filter), $this->table->text($request), ForecastLists::scenarios($filter)) ?? throw new NotFoundHttpException();
        $direction = FlowDirection::tryFrom($request->query->getString('direction')) ?? throw new NotFoundHttpException();
        $category = $request->query->has('category') ? (FlowCategory::tryFrom($request->query->getString('category')) ?? throw new NotFoundHttpException()) : null;
        if (ForecastScreen::UNDATED === $key) {
            return $this->render('@CashFlow/items.html.twig', $this->screen->undatedItems($forecast, $direction, $category));
        }
        $period = $this->screen->period($forecast, $key) ?? throw new NotFoundHttpException();

        return $this->render('@CashFlow/items.html.twig', $this->screen->items($period, $direction, $category));
    }

    #[Route('/cash-flow/balance', name: 'app_cash_flow_balance', methods: ['GET', 'POST'])]
    public function balance(Request $request): Response
    {
        $accounts = $this->accounts();
        if ([] === $accounts) {
            throw new NotFoundHttpException();
        }
        $values = [
            'account' => $request->query->getString('account', $accounts[0]->id()),
            'on' => $this->clock->today()->format('Y-m-d'),
            'amount' => '',
        ];
        if (!$request->isMethod('POST')) {
            return $this->balanceForm($accounts, $values, [], Response::HTTP_OK);
        }

        $this->checkToken($request, self::BALANCE_TOKEN);
        $values = [
            'account' => $request->request->getString('account'),
            'on' => trim($request->request->getString('on')),
            'amount' => trim($request->request->getString('amount')),
        ];
        $account = array_find($accounts, static fn (FirmBankAccount $candidate): bool => $candidate->id() === $values['account']);
        if (!$account instanceof FirmBankAccount) {
            return $this->balanceForm($accounts, $values, ['account' => 'cash_flow.balance.error.account'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        if ('' === $values['amount']) {
            return $this->balanceForm($accounts, $values, ['amount' => 'cash_flow.balance.error.amount_required'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        try {
            $this->balances->checkpoint(new RecordCheckpointInput($account->id(), $values['on'], TypedNumber::decimal($values['amount'], $request->getLocale())));
        } catch (CashFlowRefused $refused) {
            $this->denyIfForbidden($refused);

            return $this->balanceForm($accounts, $values, [$this->balanceField($refused) => 'cash_flow.balance.error.'.$refused->reason()], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        $this->addFlash('success', $this->translator->trans('cash_flow.balance.flash', ['account' => $this->screen->accountName($account), 'day' => $this->screen->day(new \DateTimeImmutable($values['on'], $this->clock->timezone()))]));

        return $this->redirectToRoute(self::ROUTE);
    }

    #[Route('/cash-flow/minimum-balance', name: 'app_cash_flow_minimum', methods: ['GET', 'POST'])]
    public function minimum(Request $request): Response
    {
        $forecast = $this->forecastOrNull() ?? throw new NotFoundHttpException();
        $current = $forecast->minimum;
        $values = ['amount' => $current instanceof Money ? $this->plain($current, $request->getLocale()) : ''];
        if (!$request->isMethod('POST')) {
            return $this->minimumForm($values, [], $current instanceof Money, Response::HTTP_OK);
        }

        $this->checkToken($request, self::MINIMUM_TOKEN);
        $clear = '1' === $request->request->getString('clear');
        $values = ['amount' => trim($request->request->getString('amount'))];
        if (!$clear && '' === $values['amount']) {
            return $this->minimumForm($values, ['amount' => 'cash_flow.minimum.error.amount_required'], $current instanceof Money, Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        try {
            $this->balances->minimum(new SetMinimumBalanceInput($clear ? null : TypedNumber::decimal($values['amount'], $request->getLocale())));
        } catch (CashFlowRefused $refused) {
            $this->denyIfForbidden($refused);

            return $this->minimumForm($values, ['amount' => 'cash_flow.minimum.error.'.$refused->reason()], $current instanceof Money, Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        $this->addFlash('success', $this->translator->trans($clear ? 'cash_flow.minimum.flash_cleared' : 'cash_flow.minimum.flash_saved'));

        return $this->redirectToRoute(self::ROUTE);
    }

    /**
     * When unbilled time of a project without its own invoicing day is assumed to be
     * invoiced: never (undated, outside every balance) or at the end of the month.
     */
    #[Route('/cash-flow/unbilled-time', name: 'app_cash_flow_unbilled_time', methods: ['GET', 'POST'])]
    public function unbilledTime(Request $request): Response
    {
        $forecast = $this->forecastOrNull() ?? throw new NotFoundHttpException();
        $value = $forecast->unbilledTimeDefault->value;
        if (!$request->isMethod('POST')) {
            return $this->unbilledTimeForm($value, null, Response::HTTP_OK);
        }

        $this->checkToken($request, self::UNBILLED_TIME_TOKEN);
        $value = $request->request->getString('unbilledTimeDefault');
        try {
            $this->balances->unbilledTimeDefault(new SetUnbilledTimeDefaultInput($value));
        } catch (CashFlowRefused $refused) {
            $this->denyIfForbidden($refused);

            return $this->unbilledTimeForm($value, 'cash_flow.unbilled_time.error.'.$refused->reason(), Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        $this->addFlash('success', $this->translator->trans('cash_flow.unbilled_time.flash_saved'));

        return $this->redirectToRoute(self::ROUTE);
    }

    /**
     * When a document is really expected to be paid, as Float and Xero's expected
     * payment date: a small dialog that sets the day or clears it, so the
     * forecast counts the document then instead of on its due day.
     */
    #[Route('/cash-flow/expected/{type}/{id}', name: 'app_cash_flow_expected', requirements: ['type' => '[a-z][a-z0-9_]{0,39}', 'id' => '[^/]{1,64}'], methods: ['GET', 'POST'])]
    public function expected(Request $request, string $type, string $id): Response
    {
        $forecast = $this->forecastOrNull() ?? throw new NotFoundHttpException();
        $line = $this->documents->line($forecast, $type, $id) ?? throw new NotFoundHttpException();
        $current = $this->documents->expectedOn($line);
        $view = ForecastScreen::WEEKS === $request->query->getString('view') ? ForecastScreen::WEEKS : null;
        $values = ['expectedOn' => ($current ?? $line->dueOn())->format('Y-m-d')];
        if (!$request->isMethod('POST')) {
            return $this->expectedForm($line, $view, $values, [], $current instanceof \DateTimeImmutable, Response::HTTP_OK);
        }

        $this->checkToken($request, self::EXPECTED_TOKEN);
        $clear = '1' === $request->request->getString('clear');
        $values = ['expectedOn' => trim($request->request->getString('expectedOn'))];
        try {
            if ($clear) {
                $this->balances->clearExpected(new ClearExpectedDateInput($type, $id));
            } elseif ('' === $values['expectedOn']) {
                return $this->expectedForm($line, $view, $values, ['expectedOn' => 'cash_flow.expected.error.required'], $current instanceof \DateTimeImmutable, Response::HTTP_UNPROCESSABLE_ENTITY);
            } else {
                $this->balances->expect(new SetExpectedDateInput($type, $id, $values['expectedOn']));
            }
        } catch (CashFlowRefused $refused) {
            $this->denyIfForbidden($refused);

            return $this->expectedForm($line, $view, $values, ['expectedOn' => 'cash_flow.expected.error.date_invalid'], $current instanceof \DateTimeImmutable, Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        $this->addFlash('success', $clear
            ? $this->translator->trans('cash_flow.expected.flash_cleared', ['document' => $line->flow->label])
            : $this->translator->trans('cash_flow.expected.flash_saved', ['document' => $line->flow->label, 'day' => $this->documents->day(new \DateTimeImmutable($values['expectedOn'], $this->clock->timezone()))]));

        return $this->redirectToRoute(self::ROUTE, null === $view ? [] : ['view' => $view]);
    }

    /**
     * The bank tab of the firm, or null without Banking: Cash flow knows that
     * screen by its route only.
     */
    private function bankUrl(): ?string
    {
        try {
            return $this->generateUrl('app_firm_bank');
        } catch (RouteNotFoundException) {
            return null;
        }
    }

    /**
     * The forecast of a view, or null before the first-run setup gave the instance its firm.
     */
    /**
     * @param list<\Foresi\CashFlow\Contract\FlowCertainty>|null $certainties
     * @param list<string>|null                                  $scenarios   the scenarios shown; every one when null
     */
    private function forecastOrNull(string $view = ForecastScreen::MONTHS, ?array $certainties = null, string $text = '', ?array $scenarios = null): ?Forecast
    {
        try {
            return $this->screen->forecast($view, $certainties, $text, $scenarios);
        } catch (CashFlowRefused $refused) {
            $this->denyIfForbidden($refused);

            return null;
        }
    }

    /**
     * @return list<FirmBankAccount>
     */
    private function accounts(): array
    {
        try {
            $this->access->denyUnlessStaff();

            $this->access->firm();

            return $this->access->accounts();
        } catch (CashFlowRefused $refused) {
            $this->denyIfForbidden($refused);

            return [];
        }
    }

    private function denyIfForbidden(CashFlowRefused $refused): void
    {
        if (RefusalKind::Forbidden === $refused->kind()) {
            throw new AccessDeniedHttpException();
        }
    }

    private function balanceField(CashFlowRefused $refused): string
    {
        return match ($refused->field()) {
            'on' => 'on',
            'amount' => 'amount',
            default => 'account',
        };
    }

    /**
     * @param list<FirmBankAccount> $accounts
     * @param array<string, string> $values
     * @param array<string, string> $errors   translation keys by field
     */
    private function balanceForm(array $accounts, array $values, array $errors, int $status): Response
    {
        $options = [];
        foreach ($accounts as $account) {
            $options[$account->id()] = $this->screen->accountName($account).' ('.$account->currency()->code().')';
        }

        return $this->render('@CashFlow/balance.html.twig', [
            'values' => $values,
            'errors' => array_map(fn (string $key): string => $this->translator->trans($key), $errors),
            'accounts' => $options,
            'today' => $this->clock->today()->format('Y-m-d'),
        ], new Response(status: $status));
    }

    /**
     * @param array<string, string> $values
     * @param array<string, string> $errors translation keys by field
     */
    private function minimumForm(array $values, array $errors, bool $set, int $status): Response
    {
        return $this->render('@CashFlow/minimum.html.twig', [
            'values' => $values,
            'errors' => array_map(fn (string $key): string => $this->translator->trans($key), $errors),
            'set' => $set,
        ], new Response(status: $status));
    }

    private function unbilledTimeForm(string $value, ?string $error, int $status): Response
    {
        return $this->render('@CashFlow/unbilled_time.html.twig', [
            'value' => $value,
            'error' => null === $error ? null : $this->translator->trans($error),
            'options' => array_map(fn (UnbilledTimeDefault $default): array => [
                'value' => $default->value,
                'label' => $this->translator->trans('cash_flow.unbilled_time.option.'.$default->value),
                'text' => $this->translator->trans('cash_flow.unbilled_time.option.'.$default->value.'_help'),
            ], UnbilledTimeDefault::cases()),
        ], new Response(status: $status));
    }

    /**
     * @param array<string, string> $values
     * @param array<string, string> $errors translation keys by field
     */
    private function expectedForm(ForecastLine $line, ?string $view, array $values, array $errors, bool $set, int $status): Response
    {
        $flow = $line->flow;

        return $this->render('@CashFlow/expected.html.twig', [
            'type' => $flow->subject->type,
            'id' => $flow->subject->id,
            'view' => $view,
            'document' => $flow->label,
            'due' => $flow->hasFlag(FlowFlag::NoDueDate) ? null : $this->documents->day($line->dueOn()),
            'values' => $values,
            'errors' => array_map(fn (string $key): string => $this->translator->trans($key), $errors),
            'set' => $set,
        ], new Response(status: $status));
    }

    /**
     * For a field, without grouping: "50000,00" in Czech.
     */
    private function plain(Money $money, string $locale): string
    {
        return MoneyFormat::field($money, $locale);
    }

    private function checkToken(Request $request, string $id): void
    {
        if (!$this->isCsrfTokenValid($id, $request->request->getString('_token'))) {
            throw new AccessDeniedHttpException('Invalid CSRF token.');
        }
    }
}
