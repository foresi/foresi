<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\TaxesAndContributions\Integration\CashFlow\Ui;

use Foresi\CashFlow\Application\CreatePlannedItemInput;
use Foresi\CashFlow\Application\PlannedItemWrites;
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
use Foresi\TaxesAndContributions\Application\View\MethodComparisonLists;
use Foresi\TaxesAndContributions\Application\View\TaxForecastLists;
use Foresi\TaxesAndContributions\Application\View\TaxPaymentLists;
use Foresi\TaxesAndContributions\Application\View\TaxSummaryLists;
use Foresi\Tests\Identity\Support\SignedInBrowser;
use Foresi\Tests\Ui\Support\ListPageAssertions;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * The page Money → Taxes and contributions with Cash flow: the year end with
 * the planned items of the forecast, the planned items that may count a levy
 * twice, and a member who finds no way to the page from the cash flow.
 */
final class TaxesPageTest extends WebTestCase
{
    use ListPageAssertions;

    private KernelBrowser $client;
    private SignedInBrowser $browser;

    protected function setUp(): void
    {
        Clock::set(new MockClock('2026-11-20 10:00:00', 'UTC'));
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->browser = new SignedInBrowser($this->client, self::getContainer()->get('doctrine.orm.entity_manager'));
    }

    protected function tearDown(): void
    {
        Clock::set(new NativeClock());
        parent::tearDown();
    }

    public function testTheOwnerSeesWhatTheyKeepToDateBesideTheYearEnd(): void
    {
        $this->signedIn(Role::Owner);
        $this->planned('in', 'revenue', '10000.00', '2026-12-15');
        $this->planned('out', 'taxes', '5005.00', '2026-12-31');

        $crawler = $this->client->request('GET', '/taxes-and-contributions');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('#sidebar [data-nav-sections] a[href="/taxes-and-contributions"]'));
        self::assertCount(1, $crawler->filter('header a[data-taxes-profile][href="/taxes-and-contributions/profile"]'));
        self::assertSame(['2025', '2026', '2027'], $crawler->filter('[data-taxes-years] a')->each(static fn (Crawler $tab): string => trim($tab->text())));
        self::assertSame('2026', trim($crawler->filter('[data-taxes-years] a[aria-current="page"]')->text()));
        self::assertSame('/taxes-and-contributions?year=2027', $crawler->filter('[data-taxes-years] a')->eq(2)->attr('href'));

        // One table: the rows to date, and the year end apart, under the forecast badge, in its own dashed column.
        self::assertSelectorTextContains('[data-taxes-summary] h2', 'What you keep');
        self::assertSame('Method: Actual costs (none in the profile, the cheaper one shown)', $this->text($crawler, '[data-taxes-method]'));
        // The levies close the levies, the child bonus comes back after them (docs/design/list-pages.md, rule 11).
        self::assertSame(['income', 'costs', 'social', 'health', 'sickness', 'income_tax', 'levies', 'child_bonus', 'take_home'], $crawler->filter('[data-taxes-summary-table] tbody tr')->each(static fn (Crawler $row): string => (string) $row->attr('data-id')));
        self::assertSame(['detail', 'subtotal', 'total'], [$crawler->filter('[data-taxes-summary-table] tr[data-id="social"]')->attr('data-row-kind'), $crawler->filter('[data-taxes-summary-table] tr[data-id="levies"]')->attr('data-row-kind'), $crawler->filter('[data-taxes-summary-table] tr[data-id="take_home"]')->attr('data-row-kind')]);
        self::assertSame('To date', $this->text($crawler, '[data-taxes-summary-table] th[data-key="to_date"]'));
        self::assertSame('At year end Forecast', $this->text($crawler, '[data-taxes-summary-table] th[data-key="year_end"]'));
        self::assertCount(0, $crawler->filter('[data-taxes-year-end-empty], [data-taxes-to-date-empty]'));
        self::assertCount(9, $crawler->filter('[data-taxes-summary-table] tbody td:nth-of-type(2) a[data-sheet]'));
        // Every month of the year counts, and the planned income as stated; the planned tax is left out.
        self::assertSame('/taxes-and-contributions/steps/2026/actual/social?part=year_end', $this->yearEnd($crawler, 'social')->attr('href'));
        self::assertStringEndsWith('– show how the year end is computed', (string) $this->yearEnd($crawler, 'social')->attr('aria-label'));
        self::assertSame("10,000\u{a0}CZK – show how the year end is computed", $this->yearEnd($crawler, 'income')->attr('aria-label'));
        self::assertSame("0\u{a0}CZK – show how the year end is computed", $this->yearEnd($crawler, 'costs')->attr('aria-label'));
        self::assertSame("0\u{a0}CZK – show how it is computed", $this->toDate($crawler, 'income')->attr('aria-label'));
        self::assertSame('/taxes-and-contributions/steps/2026/actual/all?part=year_end', $this->yearEnd($crawler, 'take_home')->attr('href'));
        // Under it, the forecast part by certainty, with what it could not split.
        self::assertSame(['document', 'schedule', 'plan'], $crawler->filter('[data-taxes-forecast] tbody tr')->each(static fn (Crawler $row): string => (string) $row->attr('data-id')));
        self::assertSame(['Source', 'Income', 'Costs'], $crawler->filter('[data-taxes-forecast] thead th')->each(static fn (Crawler $head): string => trim($head->text())));
        self::assertSame("Planned items 10,000\u{a0}CZK 0\u{a0}CZK", $this->text($crawler, '[data-taxes-forecast] tr[data-id="plan"]'));
        self::assertSame("Open documents 0\u{a0}CZK 0\u{a0}CZK", $this->text($crawler, '[data-taxes-forecast] tr[data-id="document"]'));
        self::assertSame('recurring invoices and planned items without VAT count as entered, with no VAT split', $this->text($crawler, '[data-taxes-forecast-notes]'));
        // No income yet, main activity assumed January to November: eleven months of the minimum base 17,139 at 29.2 %.
        $social = $this->toDate($crawler, 'social');
        self::assertSame('/taxes-and-contributions/steps/2026/actual/social', $social->attr('href'));
        self::assertSame("55,051\u{a0}CZK – show how it is computed", $social->attr('aria-label'));
        self::assertSame('/taxes-and-contributions/steps/2026/actual/income_tax', $this->toDate($crawler, 'income_tax')->attr('href'));
        self::assertSame('/taxes-and-contributions/steps/2026/actual/child_benefit', $this->toDate($crawler, 'child_bonus')->attr('href'));
        self::assertSame('/taxes-and-contributions/steps/2026/actual/all', $this->toDate($crawler, 'take_home')->attr('href'));
        self::assertStringStartsWith('-', trim($this->toDate($crawler, 'take_home')->text()));

        // The methods side by side, the cheaper marked, the break-even above them.
        self::assertSame(['row', 'method_actual', 'method_lump_60'], $crawler->filter('[data-taxes-comparison] thead th')->each(static fn (Crawler $column): string => (string) $column->attr('data-key')));
        self::assertSame('Actual costs cheaper', $this->text($crawler, '[data-taxes-comparison] th[data-key="method_actual"]'));
        self::assertSame('Lump sum 60%', $this->text($crawler, '[data-taxes-comparison] th[data-key="method_lump_60"]'));
        self::assertSame('Actual costs already cost as much as Lump sum 60% or less.', $this->text($crawler, '[data-taxes-break-even]'));
        self::assertSame(['profit', 'levies', 'take_home'], $crawler->filter('[data-taxes-comparison] tbody tr')->each(static fn (Crawler $row): string => (string) $row->attr('data-id')));
        self::assertSame('total', $crawler->filter('[data-taxes-comparison] tr[data-id="take_home"]')->attr('data-row-kind'));
        self::assertSame('/taxes-and-contributions/steps/2026/lump_60/profit', $crawler->filter('[data-taxes-comparison] tr[data-id="profit"] a')->eq(1)->attr('href'));

        // The credits, translated by their key, the amounts from the rule set.
        self::assertStringContainsString("Taxpayer credit Every taxpayer: 30,840\u{a0}CZK a year. 30,840\u{a0}CZK Claimed", $this->text($crawler, '[data-taxes-credit="taxpayer"]'));
        self::assertStringContainsString('Not claimed', $this->text($crawler, '[data-taxes-credit="disability"]'));
        self::assertStringContainsString("from 100\u{a0}CZK when the income reaches 134,400\u{a0}CZK", $this->text($crawler, '[data-taxes-credit="child_benefit"]'));

        self::assertStringContainsString('activity is assumed', $this->text($crawler, '[data-taxes-warnings]'));
        self::assertStringContainsString('An estimate, not a basis for the tax return.', $this->text($crawler, '[data-taxes-footer]'));
        self::assertSame('The rules of 2026: published by the authorities.', $this->text($crawler, '[data-taxes-rules]'));
        self::assertStringContainsString('the profit as the base of the insurance', $this->text($crawler, '[data-taxes-unverified]'));
        self::assertStringContainsString('carrying a tax loss forward', $this->text($crawler, '[data-taxes-gaps]'));
    }

    public function testEveryTableIsAListWithViewsInASlotOfItsOwn(): void
    {
        self::assertListWithViews(self::getContainer()->get(TaxSummaryLists::class), 'taxes.summary', ['row'], ['all' => false]);
        self::assertListWithViews(self::getContainer()->get(TaxForecastLists::class), 'taxes.forecast', ['certainty'], ['all' => false]);
        self::assertListWithViews(self::getContainer()->get(TaxPaymentLists::class), 'taxes.payments', ['state', 'due'], ['all' => false, 'open' => true, 'paid' => true]);
        self::assertListWithViews(self::getContainer()->get(MethodComparisonLists::class), 'taxes.comparison', ['row'], ['all' => false]);
        $this->signedIn(Role::Owner);
        $this->planned('in', 'revenue', '10000.00', '2026-12-15');

        $page = $this->client->request('GET', '/taxes-and-contributions?year=2026');
        self::assertResponseIsSuccessful();
        self::assertListTable($page, '[data-taxes-summary-table]', ['year' => '2026', 'widths' => '']);
        self::assertListTable($page, '[data-taxes-forecast]', ['year' => '2026', 'forecast' => ['widths' => '']], 'forecast[widths]');
        self::assertListTable($page, '[data-taxes-payments-table]', ['year' => '2026', 'payments' => ['widths' => '']], 'payments[widths]');
        self::assertListTable($page, '[data-taxes-comparison]', ['year' => '2026', 'comparison' => ['widths' => '']], 'comparison[widths]');

        // A filter keeps some figures: the levies and what the owner keeps add up those kept, as
        // the estimate adds them, open no steps and say so (docs/design/list-pages.md, rule 11).
        $page = $this->summaryFiltered(new Condition('row', 'is', 'social'));
        self::assertSame(['social', 'levies', 'take_home'], $this->ids($page, '[data-taxes-summary-table]'));
        self::assertSame("Levies of the rows shown 55,051\u{a0}CZK 60,056\u{a0}CZK", $this->text($page, '[data-taxes-summary-table] tr[data-id="levies"]'));
        self::assertSame("You keep of the rows shown -55,051\u{a0}CZK -60,056\u{a0}CZK", $this->text($page, '[data-taxes-summary-table] tr[data-id="take_home"]'));
        self::assertCount(0, $page->filter('[data-taxes-summary-table] tr[data-id="take_home"] a'));
        $page = $this->summaryFiltered(new Condition('row', 'is_any_of', ['income', 'costs', 'child_bonus']));
        self::assertSame(['income', 'costs', 'child_bonus', 'take_home'], $this->ids($page, '[data-taxes-summary-table]'), 'No levy kept, no levies.');
        self::assertSame("You keep of the rows shown 0\u{a0}CZK 10,000\u{a0}CZK", $this->text($page, '[data-taxes-summary-table] tr[data-id="take_home"]'));
        $page = $this->client->request('GET', '/taxes-and-contributions', ['q' => 'insurance']);
        self::assertSame(['social', 'health', 'sickness', 'levies', 'take_home'], $this->ids($page, '[data-taxes-summary-table]'));
        $page = $this->client->request('GET', '/taxes-and-contributions', ['q' => 'nothing like it']);
        self::assertSame([], $this->ids($page, '[data-taxes-summary-table]'));
        self::assertCount(1, $page->filter('[data-taxes-summary-table] [data-list-toolbar]'));

        // A hidden column changes no total, and the columns are remembered.
        $page = $this->client->request('GET', '/taxes-and-contributions', ['cols' => 'year_end']);
        self::assertSame(['row', 'year_end'], $page->filter('[data-taxes-summary-table] thead th')->each(static fn (Crawler $head): string => (string) $head->attr('data-key')));
        $all = $this->client->request('GET', '/taxes-and-contributions');
        self::assertSame(['row', 'year_end'], $all->filter('[data-taxes-summary-table] thead th')->each(static fn (Crawler $head): string => (string) $head->attr('data-key')));
        self::assertStringContainsString('/taxes-and-contributions/steps/2026/actual/all?part=year_end', (string) $all->filter('[data-taxes-summary-table] tr[data-id="take_home"] a')->attr('href'));

        // Each table keeps its own state: a view of the payments leaves the summary as it is.
        $page = $this->client->request('GET', '/taxes-and-contributions', ['payments' => ['view' => 'paid']]);
        self::assertSame([], $this->ids($page, '[data-taxes-payments-table]'), 'Nothing is paid yet.');
        self::assertCount(9, $page->filter('[data-taxes-summary-table] tbody tr'));
        self::assertNotSame([], $this->ids($this->client->request('GET', '/taxes-and-contributions', ['payments' => ['view' => 'open']]), '[data-taxes-payments-table]'));
        $page = $this->client->request('GET', '/taxes-and-contributions', ['forecast' => ['f' => WorkingFilter::encode(new ViewFilter([new Condition('certainty', 'is', 'plan')]))]]);
        self::assertSame(['plan'], $this->ids($page, '[data-taxes-forecast]'));
        self::assertCount(3, $page->filter('[data-taxes-comparison] tbody tr'));
        $page = $this->client->request('GET', '/taxes-and-contributions', ['comparison' => ['f' => WorkingFilter::encode(new ViewFilter([new Condition('row', 'is', 'take_home')]))]]);
        self::assertSame(['take_home'], $this->ids($page, '[data-taxes-comparison]'));

        // The builder's Apply of a table leads to its working filter, under its slot.
        $this->client->request('GET', '/taxes-and-contributions?'.http_build_query(['year' => '2026', 'forecast' => ['conditions' => '1', 'c' => [['field' => 'certainty', 'op' => 'is', 'values' => ['document']]]]]));
        self::assertResponseStatusCodeSame(303);
        $query = self::queryOf((string) $this->client->getResponse()->headers->get('Location'));
        self::assertSame('2026', $query['year']);
        self::assertIsArray($query['forecast']);
        self::assertArrayHasKey('f', $query['forecast']);
        self::assertSame(['document'], $this->ids($this->client->followRedirect(), '[data-taxes-forecast]'));
    }

    public function testThePaymentsShowWhatFallsDueAndThePlannedItemsThatMayDuplicateThem(): void
    {
        $this->signedIn(Role::Owner);
        $this->planned('out', 'taxes', '5005.00', '2026-12-31');

        $crawler = $this->client->request('GET', '/taxes-and-contributions');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-taxes-payments] h2', 'Payments');
        $december = $crawler->filter('[data-taxes-payments-table] tr[data-id="social.advance.2026-12"]');
        self::assertSame('Expected', trim($december->filter('td:last-child')->text()));
        self::assertStringContainsString('Social insurance – advance 12/2026', $december->text());
        self::assertStringContainsString('5,005', $december->text());
        self::assertStringContainsString('Dec 31, 2026', $december->text());
        self::assertSame('Overdue', trim($crawler->filter('[data-taxes-payments-table] tr[data-id="social.advance.2026-10"] td:last-child')->text()));
        // Without income, the advances to June at 5,720 paid more than the year's minimum: it comes back.
        self::assertStringContainsString('+', $crawler->filter('[data-taxes-payments-table] tr[data-id="social.overpayment.2026"]')->text());
        // The page once folded the paid ones under the open ones: they are the list's shipped views now.
        self::assertSame(['All', 'To pay 26', 'Paid 0'], $crawler->filter('[data-taxes-payments] [role="tablist"] a, [data-taxes-payments] nav a')->each(static fn (Crawler $tab): string => trim(trim(str_replace($tab->filter('span')->text(''), '', $tab->text())).' '.$tab->filter('span')->text(''))));

        $duplicate = $crawler->filter('[data-taxes-duplicates] [data-taxes-duplicate] a');
        self::assertSame('Planned taxes', trim($duplicate->text()));
        self::assertMatchesRegularExpression('#^/cash-flow/planned-costs/[0-9a-f-]{36}$#', (string) $duplicate->attr('href'));
        self::assertStringNotContainsString('may count a levy twice.', $this->text($crawler, '[data-taxes-warnings]'), 'The duplicates are named in the payments, not twice.');
        self::assertStringContainsString('no account in the profile', $this->text($crawler, '[data-taxes-warnings]'));
    }

    public function testAMemberFindsNoWayToThePageFromTheCashFlow(): void
    {
        $this->signedIn(Role::Member);

        $crawler = $this->client->request('GET', '/cash-flow');
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('a[href^="/taxes-and-contributions"]'));
    }

    private function signedIn(Role $role): void
    {
        $this->browser->seed(role: $role);
        $this->browser->signIn();
        $em = $this->browser->em();
        $em->persist(new LegalEntity('Example Sole Trader', new RegistrationNumber('CZ', '12345695'), null, new Address('Example Street 1', 'Example City', '100 00', 'CZ'), VatStatus::NotRegistered, ''));
        $em->flush();
    }

    private function planned(string $direction, string $category, string $amount, string $on): void
    {
        $user = $this->browser->em()->getRepository(User::class)->findOneBy([]);
        self::assertInstanceOf(User::class, $user);
        self::getContainer()->get(TokenStorageInterface::class)->setToken(new UsernamePasswordToken(new SecurityUser($user->id(), $user->email(), 'hash'), 'main', ['ROLE_USER']));
        self::getContainer()->get(PlannedItemWrites::class)->create(new CreatePlannedItemInput($direction, 'Planned '.$category, $category, $amount, $on));
    }

    private function toDate(Crawler $crawler, string $row): Crawler
    {
        return $crawler->filter('[data-taxes-summary-table] tr[data-id="'.$row.'"] td:nth-of-type(1) a[data-sheet]');
    }

    private function yearEnd(Crawler $crawler, string $row): Crawler
    {
        return $crawler->filter('[data-taxes-summary-table] tr[data-id="'.$row.'"] td:nth-of-type(2) a[data-sheet]');
    }

    private function summaryFiltered(Condition $condition): Crawler
    {
        return $this->client->request('GET', '/taxes-and-contributions', ['f' => WorkingFilter::encode(new ViewFilter([$condition]))]);
    }

    /**
     * @return list<string>
     */
    private function ids(Crawler $crawler, string $scope): array
    {
        return $crawler->filter($scope.' tbody tr[data-id]')->each(static fn (Crawler $row): string => (string) $row->attr('data-id'));
    }

    private function text(Crawler $crawler, string $selector): string
    {
        return (string) preg_replace('/[ \t\r\n]+/', ' ', trim($crawler->filter($selector)->text()));
    }
}
