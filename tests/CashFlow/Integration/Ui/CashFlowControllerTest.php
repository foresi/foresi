<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\CashFlow\Integration\Ui;

use Foresi\CashFlow\Application\CreatePlannedItemInput;
use Foresi\CashFlow\Application\CreateScenarioInput;
use Foresi\CashFlow\Application\PlannedItemWrites;
use Foresi\CashFlow\Application\Scenarios;
use Foresi\CashFlow\Application\View\ForecastLists;
use Foresi\CashFlow\Contract\FlowCertainty;
use Foresi\ExchangeRate\Contract\RateSource;
use Foresi\Identity\Domain\Role;
use Foresi\Identity\Domain\User;
use Foresi\Identity\Infrastructure\Security\SecurityUser;
use Foresi\Party\Domain\Address;
use Foresi\Party\Domain\LegalEntity;
use Foresi\Party\Domain\RegistrationNumber;
use Foresi\Party\Domain\VatStatus;
use Foresi\Shared\Application\View\Condition;
use Foresi\Shared\Application\View\ViewFilter;
use Foresi\Shared\Application\View\WorkingFilter;
use Foresi\Tests\ExchangeRate\Support\FakeRateSource;
use Foresi\Tests\Identity\Support\SignedInBrowser;
use Foresi\Tests\Party\Support\FirmAccounts;
use Foresi\Tests\Ui\Support\ListPageAssertions;
use Foresi\Ui\Contract\Dialog\DialogRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * The Cash flow page: the first run with an account and no balance, entering a
 * balance and the minimum balance in their dialogs, the twelve months of the
 * table, and a cell's items in the sheet.
 */
final class CashFlowControllerTest extends WebTestCase
{
    use ListPageAssertions;

    private const string IBAN = 'CZ6508000000192000145399';

    private KernelBrowser $client;
    private SignedInBrowser $browser;
    private User $user;
    private string $account;

    protected function setUp(): void
    {
        Clock::set(new MockClock('2026-11-19 10:00:00', 'UTC'));
        $this->client = self::createClient();
        $this->client->disableReboot();
        $rates = new FakeRateSource();
        $rates->publish('2026-11-18', '24.500', '21.000');
        self::getContainer()->set(RateSource::class, $rates);
        $this->browser = new SignedInBrowser($this->client, self::getContainer()->get('doctrine.orm.entity_manager'));
    }

    protected function tearDown(): void
    {
        Clock::set(new NativeClock());
        parent::tearDown();
    }

    public function testAFirmWithoutAnAccountIsAskedForOne(): void
    {
        $this->signedIn(withAccount: false);

        $this->client->request('GET', '/cash-flow');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-cash-flow-empty]', 'Add a bank account');
        self::assertSelectorNotExists('[data-cash-flow-alert]');
    }

    public function testAnAccountWithoutABalanceAsksForOne(): void
    {
        $this->signedIn();

        $crawler = $this->client->request('GET', '/cash-flow');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-cash-flow-alert]', 'The forecast is incomplete');
        self::assertSelectorTextContains('[data-cash-flow-alert]', 'CZ65 0800 0000 1920 0014 5399 has no balance yet');
        self::assertSame('/cash-flow/balance?account='.$this->account, $crawler->filter('[data-cash-flow-empty] a[data-dialog]')->attr('href'));
        self::assertCount(1, $crawler->filter('[data-cash-flow-empty]'));
        self::assertCount(1, $crawler->filter('header [data-cash-flow-balance][data-dialog]'));
        self::assertCount(1, $crawler->filter('header [data-cash-flow-minimum][data-dialog]'));
        self::assertCount(1, $crawler->filter('#sidebar [data-nav-sections] a[href="/cash-flow"]'));
        // Without JavaScript each dialog is a page of its own.
        foreach (['/cash-flow/balance', '/cash-flow/minimum-balance'] as $page) {
            $this->client->request('GET', $page);
            self::assertResponseIsSuccessful();
        }
    }

    public function testAnEnteredBalanceGivesTheFiguresAndTwelveMonths(): void
    {
        $this->signedIn();
        $values = $this->dialogForm('/cash-flow/balance', '#cash-flow-balance-form');
        self::assertSame($this->account, $values['account']);
        self::assertSame('2026-11-19', $values['on']);

        $this->dialogPost('/cash-flow/balance', ['amount' => '125000.50'] + $values);
        self::assertSame('{"location":"\\/cash-flow"}', $this->client->getResponse()->getContent());
        $crawler = $this->client->request('GET', '/cash-flow');

        self::assertSelectorNotExists('[data-cash-flow-alert]');
        self::assertSelectorNotExists('[data-cash-flow-empty]');
        $kpis = $crawler->filter('[data-kpi]');
        self::assertStringContainsString('125,001', $kpis->eq(0)->text());
        self::assertStringContainsString('Entered balance of Nov 19', $kpis->eq(0)->text());
        self::assertStringContainsString('Not set; set it under', $kpis->eq(2)->text());
        // Twelve calendar months and no week in front of them; the first starts today.
        $periods = $crawler->filter('[data-cash-flow-table] th[data-key^="period_"]');
        self::assertCount(12, $periods);
        // Two lines in every column: the month alone, then the days of a partial month or the year.
        self::assertSame('November Nov 19–30', $periods->eq(0)->text());
        self::assertSame('December 2026', $periods->eq(1)->text());
        self::assertSame('January 2027', $periods->eq(2)->text());
        self::assertSame('October 2027', $periods->eq(11)->text());
    }

    public function testThreeMonthsAreThirteenWeeksForTheChartAndTheTable(): void
    {
        $this->signedIn();
        $this->dialogPost('/cash-flow/balance', ['amount' => '60000'] + $this->dialogForm('/cash-flow/balance', '#cash-flow-balance-form'));
        $this->plan('2026-12-15', '20000.00');
        // After the thirteenth week: the months view has it, the weeks view does not.
        $this->plan('2027-03-10', '90000.00');

        $crawler = $this->client->request('GET', '/cash-flow?view=weeks');

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('3 months', $crawler->filter('[data-cash-flow-views] a[aria-current="page"]')->text());
        $periods = $crawler->filter('[data-cash-flow-table] th[data-key^="period_"]');
        self::assertCount(13, $periods);
        self::assertSame('Week 47 Nov 19–22', $periods->eq(0)->text());
        self::assertSame('Week 49 Nov 30 – Dec 6', $periods->eq(2)->text());
        self::assertStringContainsString('Week 6', $periods->eq(12)->text());
        self::assertCount(13, $crawler->filter('[data-cash-flow-chart] [data-balance-chart-target="period"]'));
        self::assertSame('Money in and out and the closing balance of each week; the table below has the figures.', $crawler->filter('[data-cash-flow-chart] svg')->attr('aria-label'));
        // The lowest point and the end are those of the thirteen weeks: the March rent is past them.
        $kpis = $crawler->filter('[data-kpi]');
        self::assertStringContainsString('40,000', $kpis->eq(1)->text());
        self::assertStringContainsString('on Dec 15', $kpis->eq(1)->text());
        self::assertStringContainsString('Feb 14', $kpis->eq(3)->text());
        // A week's cell opens its items in the sheet.
        $link = $crawler->filter('[data-cash-flow-table] tr[data-row-kind="detail"] a[data-sheet]');
        self::assertCount(1, $link);
        self::assertSame('/cash-flow/items?period=2026-W51&direction=out&category=rent', $link->attr('href'));
        $this->client->request('GET', $link->attr('href'));
        self::assertResponseIsSuccessful();

        $months = $this->client->request('GET', '/cash-flow');
        self::assertCount(12, $months->filter('[data-cash-flow-table] th[data-key^="period_"]'));
        self::assertCount(12, $months->filter('[data-cash-flow-chart] [data-balance-chart-target="period"]'));
        self::assertStringContainsString('-50,000', $months->filter('[data-kpi]')->eq(1)->text());
    }

    public function testAFutureBalanceIsRefusedInTheDialog(): void
    {
        $this->signedIn();
        $values = $this->dialogForm('/cash-flow/balance', '#cash-flow-balance-form');

        $crawler = $this->dialogPost('/cash-flow/balance', ['amount' => '100', 'on' => '2026-11-20'] + $values);

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('A balance is entered for today or a day before.', $crawler->filter('#cash-flow-balance-form')->text());
    }

    public function testAClosingBelowTheMinimumIsMarkedAndDated(): void
    {
        $this->signedIn();
        $this->dialogPost('/cash-flow/balance', ['amount' => '60000'] + $this->dialogForm('/cash-flow/balance', '#cash-flow-balance-form'));
        $this->plan('2026-12-15', '20000.00');
        $this->dialogPost('/cash-flow/minimum-balance', ['amount' => '50000'] + $this->dialogForm('/cash-flow/minimum-balance', '#cash-flow-minimum-form'));
        self::assertSame('{"location":"\\/cash-flow"}', $this->client->getResponse()->getContent());

        $crawler = $this->client->request('GET', '/cash-flow');

        self::assertStringContainsString('Below on Dec 15', $crawler->filter('[data-kpi]')->eq(2)->text());
        $closing = $crawler->filter('[data-cash-flow-table] tr[data-id="closing"] td');
        self::assertNull($closing->eq(0)->attr('data-cell-alert'));
        self::assertNotNull($closing->eq(1)->attr('data-cell-alert'));
    }

    public function testTheRuleForUnbilledTimeIsSetInItsDialog(): void
    {
        $this->signedIn();
        $this->dialogPost('/cash-flow/balance', ['amount' => '60000'] + $this->dialogForm('/cash-flow/balance', '#cash-flow-balance-form'));
        $crawler = $this->client->request('GET', '/cash-flow');
        self::assertCount(1, $crawler->filter('header [data-cash-flow-unbilled-time][data-dialog]'));

        $form = $this->dialogForm('/cash-flow/unbilled-time', '#cash-flow-unbilled-time-form');
        self::assertSame('none', $form['unbilledTimeDefault']);

        $this->dialogPost('/cash-flow/unbilled-time', ['unbilledTimeDefault' => 'sometimes'] + $form);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('Choose one of the options.', (string) $this->client->getResponse()->getContent());

        $this->dialogPost('/cash-flow/unbilled-time', ['unbilledTimeDefault' => 'end_of_month'] + $form);
        self::assertSame('{"location":"\\/cash-flow"}', $this->client->getResponse()->getContent());
        self::assertSame('end_of_month', $this->dialogForm('/cash-flow/unbilled-time', '#cash-flow-unbilled-time-form')['unbilledTimeDefault']);
    }

    public function testACellOpensItsItemsInTheSheet(): void
    {
        $this->signedIn();
        $this->dialogPost('/cash-flow/balance', ['amount' => '60000'] + $this->dialogForm('/cash-flow/balance', '#cash-flow-balance-form'));
        $this->plan('2026-12-15', '20000.00');
        $crawler = $this->client->request('GET', '/cash-flow');
        $link = $crawler->filter('[data-cash-flow-table] tr[data-row-kind="detail"] a[data-sheet]');
        self::assertCount(1, $link);
        self::assertSame('/cash-flow/items?period=2026-12&direction=out&category=rent', $link->attr('href'));

        $sheet = $this->client->request('GET', $link->attr('href'), server: ['HTTP_'.str_replace('-', '_', strtoupper(DialogRequest::HEADER)) => 'sheet']);

        self::assertResponseIsSuccessful();
        self::assertCount(1, $sheet->filter('#sheet-page'));
        self::assertStringContainsString('Money out · Rent · Dec 2026', $sheet->filter('#sheet-page')->text());
        self::assertStringContainsString('Office rent', $sheet->filter('[data-cash-flow-item]')->text());
        self::assertSame('Planned items', $sheet->filter('[data-cash-flow-item] [data-certainty]')->text());
        // A plan's source says no more than its certainty.
        self::assertCount(0, $sheet->filter('[data-cash-flow-item] [data-source]'));
        // The plan opens in place, in the same sheet; a plan has no expected day to set.
        self::assertMatchesRegularExpression('#^/cash-flow/planned-costs/[0-9a-f-]{36}$#', (string) $sheet->filter('[data-cash-flow-item] [data-in-place] a[data-cash-flow-item-link]')->attr('href'));
        self::assertCount(0, $sheet->filter('[data-cash-flow-item-expected]'));
        self::assertCount(1, $sheet->filter('#sheet-page[data-overlay-record]'), 'The items are a record, so its links load in place.');
        $this->client->request('GET', $link->attr('href'));
        self::assertResponseIsSuccessful();
    }

    public function testACertaintyFilterNarrowsTheTableAndKeepsTheBalanceOfToday(): void
    {
        $this->signedIn();
        $this->dialogPost('/cash-flow/balance', ['amount' => '60000'] + $this->dialogForm('/cash-flow/balance', '#cash-flow-balance-form'));
        $this->plan('2026-12-15', '20000.00');

        // The builder's rows become the filter in the address, the view kept.
        $this->client->request('GET', '/cash-flow', ['view' => 'weeks', 'conditions' => '1', 'c' => [['field' => 'period', 'op' => 'is', 'values' => ['weeks']], ['field' => 'certainty', 'op' => 'is_any_of', 'values' => ['document', 'estimate']]]]);
        self::assertResponseStatusCodeSame(303);
        $location = (string) $this->client->getResponse()->headers->get('Location');
        self::assertStringStartsWith('/cash-flow?view=weeks&f=', $location);
        $crawler = $this->client->request('GET', $location);

        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-cash-flow-table-empty]'));
        self::assertCount(0, $crawler->filter('[data-cash-flow-table]'));
        self::assertStringContainsString('Source: Open documents, Tax, insurance and VAT estimate', $crawler->filter('[data-cash-flow-filter]')->text());
        // The balance today is never filtered.
        self::assertStringContainsString('60,000', $crawler->filter('[data-cash-flow-kpis]')->text());

        $f = WorkingFilter::encode(new ViewFilter([new Condition('certainty', 'is', 'plan')]));
        $crawler = $this->client->request('GET', '/cash-flow', ['f' => $f]);
        $link = $crawler->filter('[data-cash-flow-table] tr[data-row-kind="detail"] a[data-sheet]');
        self::assertCount(1, $link);
        self::assertSame('/cash-flow/items?period=2026-12&direction=out&category=rent&f='.$f, $link->attr('href'));
        self::assertSame('/cash-flow', $crawler->filter('[data-cash-flow-views] a')->first()->attr('href'), 'A view opens with its own filter.');
        $sheet = $this->client->request('GET', $link->attr('href'));
        self::assertStringContainsString('Office rent', $sheet->filter('[data-cash-flow-item]')->text());

        // A filter that leaves the plan out leaves its items out of the sheet too.
        $none = WorkingFilter::encode(new ViewFilter([new Condition('certainty', 'is_not', 'plan')]));
        $sheet = $this->client->request('GET', '/cash-flow/items?period=2026-12&direction=out&category=rent&f='.$none);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $sheet->filter('[data-cash-flow-item]'));
    }

    public function testTheForecastIsAListWithViews(): void
    {
        self::assertListWithViews(self::getContainer()->get(ForecastLists::class), 'cash_flow.forecast', ['certainty', 'period'], ['all' => false, 'weeks' => false]);
        self::assertSame(['certainty'], self::getContainer()->get(ForecastLists::class)->list()->pinned);
        $this->signedIn();
        $this->dialogPost('/cash-flow/balance', ['amount' => '60000'] + $this->dialogForm('/cash-flow/balance', '#cash-flow-balance-form'));
        $this->plan('2026-12-15', '20000.00');

        $crawler = $this->client->request('GET', '/cash-flow');
        self::assertCount(1, $crawler->filter('[data-list-toolbar]'));
        self::assertSame('widths', $crawler->filter('[data-column-resize-param-value]')->attr('data-column-resize-param-value'));
        self::assertSame(['widths' => ''], self::queryOf((string) $crawler->filter('[data-column-picker-reset]')->attr('href')));
        self::assertSame(['view' => 'weeks', 'widths' => ''], self::queryOf((string) $this->client->request('GET', '/cash-flow?view=weeks')->filter('[data-column-picker-reset]')->attr('href')));
        // The rows in their order: balances and directions strong, a category indented under its direction, the closing last.
        self::assertSame(['opening total', 'in total', 'out total', 'out.rent detail', 'closing closing'], $crawler->filter('[data-cash-flow-table] tr[data-id]')->each(static fn (Crawler $row): string => $row->attr('data-id').' '.$row->attr('data-row-kind')));
        self::assertSame(['Opening balance', 'Money in', 'Money out', 'Rent', 'Closing balance'], $crawler->filter('[data-cash-flow-table] tr[data-id] th[scope="row"]')->each(static fn (Crawler $head): string => trim($head->text())));
        // Without anything undated there is no such column.
        self::assertCount(0, $crawler->filter('[data-cash-flow-table] th[data-key="undated"]'));

        // The search narrows what is forecast and goes with the links to the items, and with the other view.
        $crawler = $this->client->request('GET', '/cash-flow?q=%20office%20');
        $link = $crawler->filter('[data-cash-flow-table] tr[data-row-kind="detail"] a[data-sheet]');
        self::assertSame('/cash-flow/items?period=2026-12&direction=out&category=rent&q=office', $link->attr('href'));
        self::assertSame('/cash-flow?view=weeks&q=office', $crawler->filter('[data-cash-flow-views] a')->last()->attr('href'));
        self::assertCount(1, $this->client->request('GET', $link->attr('href'))->filter('[data-cash-flow-item]'));
        self::assertCount(0, $this->client->request('GET', '/cash-flow/items?period=2026-12&direction=out&category=rent&q=nothing')->filter('[data-cash-flow-item]'));
        $crawler = $this->client->request('GET', '/cash-flow?q=nothing');
        self::assertCount(1, $crawler->filter('[data-cash-flow-table-empty]'));
        self::assertSame('/cash-flow', $crawler->filter('[data-cash-flow-table-empty] a')->attr('href'));
        self::assertCount(1, $crawler->filter('[data-list-toolbar]'));

        // The periods are a field: weeks as a working filter of All, which its tab marks as changed, and months in the view of weeks.
        $this->client->request('GET', '/cash-flow', ['conditions' => '1', 'c' => [['field' => 'period', 'op' => 'is', 'values' => ['weeks']], ['field' => 'certainty', 'op' => 'is', 'values' => ['plan']]]]);
        $crawler = $this->client->followRedirect();
        self::assertCount(13, $crawler->filter('[data-cash-flow-table] th[data-key^="period_"]'));
        // The items are of the certainty only: which periods are shown is in the key of the period.
        self::assertSame('/cash-flow/items?period=2026-W51&direction=out&category=rent&f='.WorkingFilter::encode(new ViewFilter([new Condition('certainty', 'is', 'plan')])), $crawler->filter('[data-cash-flow-table] tr[data-row-kind="detail"] a[data-sheet]')->attr('href'));
        $this->client->request('GET', '/cash-flow', ['view' => 'weeks', 'conditions' => '1', 'c' => [['field' => 'period', 'op' => 'is_not', 'values' => ['weeks']]]]);
        self::assertCount(12, $this->client->followRedirect()->filter('[data-cash-flow-table] th[data-key^="period_"]'));

        // A hidden period changes no figure and is remembered per view; the weeks keep theirs.
        $heads = static fn (Crawler $page): array => $page->filter('[data-cash-flow-table] thead th')->each(static fn (Crawler $head): string => (string) $head->attr('data-key'));
        $crawler = $this->client->request('GET', '/cash-flow?cols=period_2,period_3');
        self::assertSame(['row', 'period_2', 'period_3'], $heads($crawler));
        self::assertSame(["Closing balance 40,000\u{a0}CZK 40,000\u{a0}CZK"], $crawler->filter('[data-cash-flow-table] tr[data-id="closing"]')->each(static fn (Crawler $row): string => (string) preg_replace('/[ \n]+/', ' ', trim($row->text(null, false)))));
        self::assertSame(['row', 'period_2', 'period_3'], $heads($this->client->request('GET', '/cash-flow')));
        self::assertCount(14, $heads($this->client->request('GET', '/cash-flow?view=weeks')));
    }

    /**
     * @param list<Condition>   $conditions
     * @param list<string>|null $certainties
     */
    #[DataProvider('filters')]
    public function testAFilterSaysWhatIsForecast(array $conditions, ?array $certainties, string $periods): void
    {
        $filter = new ViewFilter($conditions);

        $kept = ForecastLists::certainties($filter);
        self::assertSame($certainties, null === $kept ? null : array_map(static fn (FlowCertainty $certainty): string => $certainty->value, $kept));
        self::assertSame($periods, ForecastLists::periods($filter));
    }

    /**
     * @return iterable<string, array{list<Condition>, list<string>|null, string}>
     */
    public static function filters(): iterable
    {
        $all = FlowCertainty::values();

        yield 'nothing' => [[], null, 'months'];
        yield 'one' => [[new Condition('certainty', 'is', 'plan')], ['plan'], 'months'];
        yield 'not one' => [[new Condition('certainty', 'is_not', 'plan')], array_values(array_diff($all, ['plan'])), 'months'];
        yield 'some' => [[new Condition('certainty', 'is_any_of', ['plan', 'document'])], array_values(array_intersect($all, ['plan', 'document'])), 'months'];
        yield 'none of some' => [[new Condition('certainty', 'is_none_of', ['plan', 'document'])], array_values(array_diff($all, ['plan', 'document'])), 'months'];
        yield 'each narrows' => [[new Condition('certainty', 'is_any_of', ['plan', 'document']), new Condition('certainty', 'is_not', 'plan')], ['document'], 'months'];
        yield 'nothing is left' => [[new Condition('certainty', 'is', 'document'), new Condition('certainty', 'is', 'plan')], [], 'months'];
        yield 'weeks' => [[new Condition('period', 'is', 'weeks')], null, 'weeks'];
        yield 'no months' => [[new Condition('period', 'is_not', 'months')], null, 'weeks'];
        yield 'both' => [[new Condition('period', 'is_any_of', ['months', 'weeks'])], null, 'months'];
        yield 'neither' => [[new Condition('period', 'is', 'weeks'), new Condition('period', 'is', 'months')], null, 'months'];
        yield 'weeks of plans' => [[new Condition('period', 'is', 'weeks'), new Condition('certainty', 'is', 'plan')], ['plan'], 'weeks'];
    }

    public function testAGuestMayNotSeeTheCashFlow(): void
    {
        $this->browser->seed(role: Role::Guest);
        $this->browser->signIn();

        $this->client->request('GET', '/cash-flow');

        self::assertResponseStatusCodeSame(403);
    }

    private function signedIn(bool $withAccount = true): void
    {
        $this->user = $this->browser->seed();
        $this->browser->signIn();
        $em = $this->browser->em();
        $firm = new LegalEntity('Example Firm s.r.o.', new RegistrationNumber('CZ', '12345695'), null, new Address('Example Street 1', 'Example City', '100 00', 'CZ'), VatStatus::NotRegistered, '');
        $em->persist($firm);
        if ($withAccount) {
            $this->account = FirmAccounts::add($em, self::IBAN)->id();
        }
        $em->flush();
    }

    public function testOtherScenariosAreDashedLinesAndTheFilterKeepsOne(): void
    {
        $this->signedIn();
        $this->dialogPost('/cash-flow/balance', ['amount' => '60000'] + $this->dialogForm('/cash-flow/balance', '#cash-flow-balance-form'));
        $this->plan('2026-12-15', '20000.00');
        $scenarios = self::getContainer()->get(Scenarios::class);
        $main = $scenarios->main();
        // A copy of the plan, and a hire only in it.
        $hire = $scenarios->create(new CreateScenarioInput('Hire', $main->id()));
        self::getContainer()->get(PlannedItemWrites::class)->create(new CreatePlannedItemInput('out', 'Salary', 'payroll', '30000.00', '2027-01-10', scenarioIds: [$hire->id()]));
        // The filter offers the scenarios by name, the unnamed main plan by the key the filter translates, and pins them.
        $list = self::getContainer()->get(ForecastLists::class)->list();
        self::assertSame(['certainty', 'scenario'], $list->pinned);
        self::assertSame([$main->id() => 'cash_flow.scenario.default_name', $hire->id() => 'Hire'], $list->field('scenario')?->optionLabels);

        $crawler = $this->client->request('GET', '/cash-flow');

        self::assertResponseIsSuccessful();
        // The main plan as today, the hire dashed beside it, with its closing of each month in the tooltip.
        self::assertCount(1, $crawler->filter('[data-cash-flow-chart] path[data-series="other"]'));
        self::assertStringContainsString('Hire', $crawler->filter('[data-balance-chart-legend]')->text());
        self::assertStringContainsString('Balance – Main plan', $crawler->filter('[data-balance-chart-legend]')->text());
        // The hire's end and lowest point in the legend: 60,000 − 20,000 − 30,000.
        self::assertStringContainsString('(end 10,000', $crawler->filter('[data-balance-chart-other-note]')->text());
        self::assertStringContainsString('lowest 10,000', $crawler->filter('[data-balance-chart-other-note]')->text());
        self::assertStringStartsWith('10,000', (string) $crawler->filter('[data-cash-flow-chart] [data-balance-chart-target="period"]')->eq(2)->attr('data-other0'));
        self::assertStringContainsString('40,000', $crawler->filter('[data-kpi]')->eq(3)->text());

        // Kept alone, the hire is the forecast: no other line, and its own end.
        $only = $this->client->request('GET', '/cash-flow', ['f' => WorkingFilter::encode(new ViewFilter([new Condition('scenario', 'is', $hire->id())]))]);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $only->filter('[data-cash-flow-chart] path[data-series="other"]'));
        self::assertStringContainsString('10,000', $only->filter('[data-kpi]')->eq(3)->text());
    }

    public function testOneScenarioIsNoChoiceInTheFilter(): void
    {
        $this->signedIn();
        $this->plan('2026-12-15', '20000.00');
        self::getContainer()->get(Scenarios::class)->main();

        $list = self::getContainer()->get(ForecastLists::class)->list();

        self::assertNull($list->field('scenario'));
        self::assertSame(['certainty'], $list->pinned);
    }

    public function testTheFilterNamesEachScenarioItKeepsOnce(): void
    {
        self::assertNull(ForecastLists::scenarios(new ViewFilter([new Condition('certainty', 'is', 'plan')])));
        self::assertSame(['a', 'b'], ForecastLists::scenarios(new ViewFilter([new Condition('scenario', 'is_any_of', ['a', 'b']), new Condition('scenario', 'is', 'a')])));
    }

    private function plan(string $on, string $amount): void
    {
        self::getContainer()->get(TokenStorageInterface::class)->setToken(new UsernamePasswordToken(new SecurityUser($this->user->id(), $this->user->email(), 'hash'), 'main', ['ROLE_USER']));
        self::getContainer()->get(PlannedItemWrites::class)->create(new CreatePlannedItemInput('out', 'Office rent', 'rent', $amount, $on));
    }

    /**
     * @return array<string, string>
     */
    private function dialogForm(string $url, string $form): array
    {
        $crawler = $this->client->request('GET', $url, server: ['HTTP_'.str_replace('-', '_', strtoupper(DialogRequest::HEADER)) => '1']);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('dialog#dialog-page'));

        /** @var array<string, string> $values */
        $values = $crawler->filter($form)->form()->getPhpValues();

        return $values;
    }

    /**
     * @param array<string, string> $values
     */
    private function dialogPost(string $url, array $values): Crawler
    {
        return $this->client->request('POST', $url, $values, server: ['HTTP_'.str_replace('-', '_', strtoupper(DialogRequest::HEADER)) => '1']);
    }
}
