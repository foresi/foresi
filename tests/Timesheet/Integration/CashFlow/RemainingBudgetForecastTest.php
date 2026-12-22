<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Timesheet\Integration\CashFlow;

use Foresi\CashFlow\Application\Forecast;
use Foresi\CashFlow\Application\Forecasts;
use Foresi\CashFlow\Application\HiddenTotal;
use Foresi\CashFlow\Application\UndatedLine;
use Foresi\CashFlow\Contract\FlowCertainty;
use Foresi\CashFlow\Contract\FlowDirection;
use Foresi\CashFlow\Contract\ForecastQuery;
use Foresi\CashFlow\Contract\ForecastReader;
use Foresi\CashFlow\Infrastructure\Api\CashFlowJson;
use Foresi\CashFlow\Infrastructure\Screen\ForecastScreen;
use Foresi\Party\Domain\Address;
use Foresi\Party\Domain\LegalEntity;
use Foresi\Party\Domain\Party;
use Foresi\Party\Domain\PartyKind;
use Foresi\Party\Domain\RegistrationNumber;
use Foresi\Party\Domain\VatStatus;
use Foresi\Shared\Domain\Currency;
use Foresi\Shared\Domain\Money;
use Foresi\Tests\Party\Support\FirmAccounts;
use Foresi\Tests\Shared\Support\ScreenAddress;
use Foresi\Tests\Work\Application\WorkTestCase;
use Foresi\Timesheet\Application\ManageTime;
use Foresi\Timesheet\Application\ProjectBudgets;
use Foresi\Timesheet\Application\ProjectTimeSettings;
use Foresi\Timesheet\Domain\BudgetCounting;
use Foresi\Timesheet\Integration\CashFlow\RemainingBudgetFlows;
use Foresi\Timesheet\Integration\CashFlow\UnbilledTimeFlows;
use Foresi\Work\Domain\Project;
use Foresi\Work\Domain\WorkflowTemplate;

/**
 * The hours left of a project's budget as money (ADR 0067): income without a day, outside every
 * balance, at the project's rate; logged time leaves it for unbilled time, so nothing is counted
 * twice; over budget, without a rate or archived it gives nothing. Only an owner sees the amounts.
 */
final class RemainingBudgetForecastTest extends WorkTestCase
{
    private ManageTime $time;
    private ProjectBudgets $budgets;
    private Party $customer;
    private Project $pilot;

    protected function setUp(): void
    {
        parent::setUp();
        $this->time = self::getContainer()->get(ManageTime::class);
        $this->budgets = self::getContainer()->get(ProjectBudgets::class);
        $this->em->persist(new LegalEntity('Example Firm s.r.o.', new RegistrationNumber('CZ', '12345695'), null, new Address('Example Street 1', 'Example City', '100 00', 'CZ'), VatStatus::NotRegistered, ''));
        FirmAccounts::add($this->em, 'CZ6508000000192000145399');
        $this->customer = new Party(PartyKind::Company, 'Example Customer a.s.', new RegistrationNumber('CZ', '87654320'), null, '');
        $this->em->persist($this->customer);
        $this->em->flush();

        $this->pilot = $this->projects->create('Pilot', $this->customer->id(), WorkflowTemplate::Simple);
        self::getContainer()->get(ProjectTimeSettings::class)->setHourlyRate($this->pilot->id(), Money::of('950', Currency::of('CZK')));
        // 50 h approved.
        $this->budgets->add($this->pilot->id(), 3_000);
    }

    public function testTheHoursLeftAreIncomeWithoutADay(): void
    {
        $forecast = $this->forecast();
        // 50 h × 950 CZK.
        self::assertSame([[RemainingBudgetFlows::KEY, 'Pilot', 4_750_000, FlowCertainty::Budget, $this->customer->id()]], $this->lines($forecast, RemainingBudgetFlows::KEY));
        // In no balance and not in what other modules read, such as the taxes forecast.
        self::assertSame(0, $forecast->lowest->minor());
        $read = self::getContainer()->get(ForecastReader::class)->read(new ForecastQuery(new \DateTimeImmutable('2026-11-10'), new \DateTimeImmutable('2027-11-09')));
        self::assertSame([], array_values(array_filter($read->flows, static fn ($flow): bool => RemainingBudgetFlows::KEY === $flow->source)));
        // The source filter keeps it or not.
        self::assertSame([], $this->forecast([FlowCertainty::Work])->undated->lines);
        self::assertCount(1, $this->forecast([FlowCertainty::Budget])->undated->lines);
        // The API names its certainty, and the item leads to the project's Budget tab.
        $json = CashFlowJson::forecast($forecast, $this->firm());
        self::assertIsArray($json['undated']);
        self::assertIsArray($json['undated']['items']);
        self::assertIsArray($json['undated']['items'][0]);
        self::assertSame('budget', $json['undated']['items'][0]['certainty']);
        self::assertSame(['type' => 'project_remaining_budget', 'id' => $this->pilot->id(), 'url' => '/api/v1/project-budgets?project_id='.$this->pilot->id()], $json['undated']['items'][0]['subject']);
        $items = self::getContainer()->get(ForecastScreen::class)->undatedItems($forecast, FlowDirection::In, null);
        self::assertSame(ScreenAddress::of('/time/budgets/'.$this->pilot->id()), $items['items'][0]['href']);
        self::assertSame('Zbývající rozpočty', $items['items'][0]['certainty']);
    }

    public function testLoggedTimeMovesToUnbilledTimeAndIsNeverCountedTwice(): void
    {
        // 10 h logged and billable: 40 h left of the budget, 10 h waiting to be invoiced, 47,500 CZK in all.
        $this->time->log($this->pilot->id(), null, new \DateTimeImmutable('2026-11-02'), 600, billable: true);

        $forecast = $this->forecast();
        self::assertSame([[RemainingBudgetFlows::KEY, 'Pilot', 3_800_000, FlowCertainty::Budget, $this->customer->id()]], $this->lines($forecast, RemainingBudgetFlows::KEY));
        self::assertSame([[UnbilledTimeFlows::KEY, 'Pilot', 950_000, FlowCertainty::Work, $this->customer->id()]], $this->lines($forecast, UnbilledTimeFlows::KEY));
        self::assertSame(['revenue' => 4_750_000], array_map(static fn (Money $money): int => $money->minor(), $forecast->undated->inflows));
    }

    public function testTheBudgetCountsTheTimeTheProjectCounts(): void
    {
        // Time not billable uses the budget, unless only billable time counts.
        $this->time->log($this->pilot->id(), null, new \DateTimeImmutable('2026-11-02'), 600, billable: false);
        self::assertSame(3_800_000, $this->lines($this->forecast(), RemainingBudgetFlows::KEY)[0][2]);

        $this->budgets->count($this->pilot->id(), BudgetCounting::Billable);
        self::assertSame(4_750_000, $this->lines($this->forecast(), RemainingBudgetFlows::KEY)[0][2]);
    }

    public function testNothingIsLeftOverBudgetWithoutARateOrArchived(): void
    {
        // A budget cut to 9 h and 10 h logged: over budget, nothing left to invoice, never below zero.
        $this->budgets->add($this->pilot->id(), -2_460);
        $this->time->log($this->pilot->id(), null, new \DateTimeImmutable('2026-11-02'), 600, billable: false);
        self::assertSame([], $this->lines($this->forecast(), RemainingBudgetFlows::KEY));

        // An internal project without a rate has hours left and no money.
        $internal = $this->projects->create('Internal', null, WorkflowTemplate::Simple);
        $this->budgets->add($internal->id(), 600);
        self::assertSame([], $this->lines($this->forecast(), RemainingBudgetFlows::KEY));

        // An archived project's budget will not be worked.
        $archived = $this->projects->create('Archived', $this->customer->id(), WorkflowTemplate::Simple);
        self::getContainer()->get(ProjectTimeSettings::class)->setHourlyRate($archived->id(), Money::of('1000', Currency::of('CZK')));
        $this->budgets->add($archived->id(), 600);
        $before = $this->forecast();
        self::assertSame(['Archived'], array_column($this->lines($before, RemainingBudgetFlows::KEY), 1));
        $this->projects->archive($archived->id());
        self::assertSame([], $this->lines($this->forecast(), RemainingBudgetFlows::KEY));
    }

    public function testOnlyAnOwnerReadsWhatTheBudgetIsWorth(): void
    {
        // A member sees the total of the source, never a project's amount, which tells its rate.
        $this->signIn($this->member);
        $forecast = $this->forecast();
        self::assertSame([], $this->lines($forecast, RemainingBudgetFlows::KEY));
        self::assertContains(RemainingBudgetFlows::KEY, $forecast->restrictedSources);
        self::assertSame([[RemainingBudgetFlows::KEY, 4_750_000, 1]], array_map(static fn (HiddenTotal $hidden): array => [$hidden->source, $hidden->amount->minor(), $hidden->count], array_values(array_filter($forecast->undated->hidden, static fn (HiddenTotal $hidden): bool => RemainingBudgetFlows::KEY === $hidden->source))));
    }

    /**
     * @return list<array{string, string, int, FlowCertainty, ?string}>
     */
    private function lines(Forecast $forecast, string $source): array
    {
        return array_values(array_map(
            static fn (UndatedLine $line): array => [$line->flow->source, $line->flow->label, $line->amount->minor(), $line->flow->certainty, $line->flow->counterpartyId],
            array_filter($forecast->undated->lines, static fn (UndatedLine $line): bool => $source === $line->flow->source),
        ));
    }

    /**
     * @param list<FlowCertainty>|null $certainties
     */
    private function forecast(?array $certainties = null): Forecast
    {
        return self::getContainer()->get(Forecasts::class)->of(certainties: $certainties);
    }

    private function firm(): LegalEntity
    {
        $firm = $this->em->getRepository(LegalEntity::class)->findOneBy([]);
        self::assertInstanceOf(LegalEntity::class, $firm);

        return $firm;
    }
}
