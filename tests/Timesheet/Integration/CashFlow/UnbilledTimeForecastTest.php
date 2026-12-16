<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Timesheet\Integration\CashFlow;

use Foresi\CashFlow\Application\Forecast;
use Foresi\CashFlow\Application\Forecasts;
use Foresi\CashFlow\Application\UndatedLine;
use Foresi\CashFlow\Contract\FlowCertainty;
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
use Foresi\Timesheet\Application\ProjectTimeSettings;
use Foresi\Timesheet\Domain\TimeEntry;
use Foresi\Timesheet\Integration\CashFlow\UnbilledTimeFlows;
use Foresi\Work\Domain\Project;
use Foresi\Work\Domain\WorkflowTemplate;

/**
 * Billable time not invoiced yet as money (ADR 0057) in the cash-flow forecast as income without a day, outside
 * every balance, until it is invoiced. Only an owner sees what it is worth.
 */
final class UnbilledTimeForecastTest extends WorkTestCase
{
    private ManageTime $time;
    private Party $customer;
    private Project $website;

    protected function setUp(): void
    {
        parent::setUp();
        $this->time = self::getContainer()->get(ManageTime::class);
        $this->em->persist(new LegalEntity('Example Firm s.r.o.', new RegistrationNumber('CZ', '12345695'), null, new Address('Example Street 1', 'Example City', '100 00', 'CZ'), VatStatus::NotRegistered, ''));
        FirmAccounts::add($this->em, 'CZ6508000000192000145399');
        $this->customer = new Party(PartyKind::Company, 'Example Customer a.s.', new RegistrationNumber('CZ', '87654320'), null, '');
        $this->em->persist($this->customer);
        $this->em->flush();

        $this->website = $this->projects->create('Website', $this->customer->id(), WorkflowTemplate::Simple);
        self::getContainer()->get(ProjectTimeSettings::class)->setHourlyRate($this->website->id(), Money::of('950', Currency::of('CZK')));
    }

    public function testTimeNotInvoicedIsIncomeWithoutADayUntilItIsInvoiced(): void
    {
        // 25 h 50 min at 950 CZK in two entries: 25.83 h, 24,538.50 CZK.
        $first = $this->logged($this->website, '2026-11-02', 1_000);
        $second = $this->logged($this->website, '2026-11-03', 550);
        // Neither time not billable nor a timer that still runs is waiting to be invoiced.
        $this->time->log($this->website->id(), null, new \DateTimeImmutable('2026-11-03'), 60, billable: false);
        $this->time->startTimer($this->website->id(), null, billable: true);

        $forecast = $this->forecast();
        self::assertSame([[UnbilledTimeFlows::KEY, 'Website', 2_453_850, FlowCertainty::Work, $this->customer->id()]], array_map(
            static fn (UndatedLine $line): array => [$line->flow->source, $line->flow->label, $line->amount->minor(), $line->flow->certainty, $line->flow->counterpartyId],
            $forecast->undated->lines,
        ));
        self::assertSame(['revenue' => 2_453_850], array_map(static fn (Money $money): int => $money->minor(), $forecast->undated->inflows));
        // In no balance and not in what other modules read, such as the taxes forecast.
        self::assertSame(0, $forecast->lowest->minor());
        $read = self::getContainer()->get(ForecastReader::class)->read(new ForecastQuery(new \DateTimeImmutable('2026-11-10'), new \DateTimeImmutable('2027-11-09')));
        self::assertSame([], array_values(array_filter($read->flows, static fn ($flow): bool => UnbilledTimeFlows::KEY === $flow->source)));
        // The source filter keeps it or not.
        self::assertSame([], $this->forecast([FlowCertainty::Document])->undated->lines);
        self::assertCount(1, $this->forecast([FlowCertainty::Work])->undated->lines);
        // The API names its certainty, and the item leads to the report of the project's unbilled time.
        $json = CashFlowJson::forecast($forecast, $this->firm());
        self::assertIsArray($json['undated']);
        self::assertIsArray($json['undated']['items']);
        self::assertIsArray($json['undated']['items'][0]);
        self::assertSame('work', $json['undated']['items'][0]['certainty']);
        self::assertSame(['type' => 'project_unbilled_time', 'id' => $this->website->id(), 'url' => '/api/v1/time-entries/unbilled?project_id='.$this->website->id()], $json['undated']['items'][0]['subject']);
        $items = self::getContainer()->get(ForecastScreen::class)->undatedItems($forecast, \Foresi\CashFlow\Contract\FlowDirection::In, null);
        self::assertSame(ScreenAddress::of('/time/unbilled/'.$this->website->id()), $items['items'][0]['href']);
        // The kernel speaks the firm's language, Czech.
        self::assertSame('Nevyfakturovaný čas', $items['items'][0]['certainty']);

        // Invoicing the time moves it out: the invoice is counted as a document.
        foreach ([$first, $second] as $entryId) {
            $entry = $this->em->find(TimeEntry::class, $entryId);
            self::assertInstanceOf(TimeEntry::class, $entry);
            $entry->invoice('0190a0a0-0000-7000-8000-000000000001', '0190a0a0-0000-7000-8000-000000000002', Money::of('950', Currency::of('CZK')), (int) $entry->minutes());
        }
        $this->em->flush();
        self::assertTrue($this->forecast()->undated->isEmpty());
    }

    public function testOnlyAnOwnerReadsWhatTheTimeIsWorth(): void
    {
        $this->logged($this->website, '2026-11-02', 1_000);
        $this->logged($this->website, '2026-11-03', 550);

        self::assertCount(1, $this->forecast()->undated->lines);

        // A member sees the total of the source, never a project's amount, which tells its rate.
        $this->signIn($this->member);
        $forecast = $this->forecast();
        self::assertSame([], $forecast->undated->lines);
        self::assertContains(UnbilledTimeFlows::KEY, $forecast->restrictedSources);
        self::assertSame([[UnbilledTimeFlows::KEY, 2_453_850, 1]], array_map(static fn (\Foresi\CashFlow\Application\HiddenTotal $hidden): array => [$hidden->source, $hidden->amount->minor(), $hidden->count], $forecast->undated->hidden));
    }

    private function logged(Project $project, string $day, int $minutes): string
    {
        return $this->time->log($project->id(), null, new \DateTimeImmutable($day), $minutes, billable: true)->id();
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
