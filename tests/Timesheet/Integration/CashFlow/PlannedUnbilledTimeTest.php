<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Timesheet\Integration\CashFlow;

use Foresi\CashFlow\Application\BalanceWrites;
use Foresi\CashFlow\Application\CashFlowStore;
use Foresi\CashFlow\Application\ClearExpectedDateInput;
use Foresi\CashFlow\Application\Forecast;
use Foresi\CashFlow\Application\ForecastLine;
use Foresi\CashFlow\Application\Forecasts;
use Foresi\CashFlow\Application\PeriodForecast;
use Foresi\CashFlow\Application\SetExpectedDateInput;
use Foresi\CashFlow\Application\SetUnbilledTimeDefaultInput;
use Foresi\CashFlow\Application\UndatedLine;
use Foresi\CashFlow\Contract\FlowCertainty;
use Foresi\CashFlow\Contract\FlowFlag;
use Foresi\CashFlow\Contract\PlannedInvoice;
use Foresi\CashFlow\Contract\PlannedInvoiceSource;
use Foresi\CashFlow\Infrastructure\Api\CashFlowJson;
use Foresi\Identity\Application\ApiTokenGrant;
use Foresi\Identity\Domain\ApiScope;
use Foresi\Identity\Infrastructure\Security\SecurityApiTokenContext;
use Foresi\Invoicing\Contract\DocumentLanguage;
use Foresi\Invoicing\Contract\InvoicingDefaults;
use Foresi\Invoicing\Contract\PartyInvoicingDefaults;
use Foresi\Invoicing\Contract\PaymentMethod;
use Foresi\Invoicing\Integration\CashFlow\InvoiceFlows;
use Foresi\Party\Domain\Address;
use Foresi\Party\Domain\AddressType;
use Foresi\Party\Domain\LegalEntity;
use Foresi\Party\Domain\Party;
use Foresi\Party\Domain\PartyAddress;
use Foresi\Party\Domain\PartyKind;
use Foresi\Party\Domain\RegistrationNumber;
use Foresi\Party\Domain\VatStatus;
use Foresi\Shared\Contract\Refused;
use Foresi\Shared\Domain\Currency;
use Foresi\Shared\Domain\Money;
use Foresi\Tests\Party\Support\FirmAccounts;
use Foresi\Tests\Work\Application\WorkTestCase;
use Foresi\Timesheet\Application\ManageTime;
use Foresi\Timesheet\Application\ProjectTimeSettings;
use Foresi\Timesheet\Integration\CashFlow\UnbilledTimeFlows;
use Foresi\Timesheet\Integration\Invoicing\Api\InvoiceTimeHandler;
use Foresi\Timesheet\Integration\Invoicing\Api\InvoiceTimeInput;
use Foresi\Work\Domain\Project;
use Foresi\Work\Domain\WorkflowTemplate;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * Unbilled time planned to the day it is invoiced: the day set on the project, else the firm's rule, else none.
 * Its money comes in the client's due days after that day, as a planned invoice of a deal.
 */
final class PlannedUnbilledTimeTest extends WorkTestCase
{
    private ManageTime $time;
    private BalanceWrites $writes;
    private Party $customer;
    private Project $website;

    protected function setUp(): void
    {
        parent::setUp();
        $this->clock->modify('2026-12-17 09:00:00');
        $this->time = self::getContainer()->get(ManageTime::class);
        $this->writes = self::getContainer()->get(BalanceWrites::class);
        $this->em->persist(new LegalEntity('Example Firm s.r.o.', new RegistrationNumber('CZ', '12345695'), null, new Address('Example Street 1', 'Example City', '100 00', 'CZ'), VatStatus::NotRegistered, 'Example register, entry C 1'));
        FirmAccounts::add($this->em, 'CZ6508000000192000145399');
        $this->customer = new Party(PartyKind::Company, 'Example Customer a.s.', new RegistrationNumber('CZ', '87654320'), null, '');
        $this->em->persist($this->customer);
        $this->em->persist(new PartyAddress($this->customer, AddressType::Billing, new Address('Customer Street 2', 'Customer City', '200 00', 'CZ')));
        $this->em->flush();

        $this->website = $this->projects->create('Website', $this->customer->id(), WorkflowTemplate::Simple);
        self::getContainer()->get(ProjectTimeSettings::class)->setHourlyRate($this->website->id(), Money::of('1000', Currency::of('CZK')));
        // 10 h at 1,000 CZK.
        $this->logged('2026-12-01', 600);
    }

    public function testWithoutADayAndWithoutARuleTheTimeStaysUndated(): void
    {
        $forecast = $this->forecast();

        self::assertSame([], $this->unbilledLines($forecast));
        self::assertCount(1, $forecast->undated->lines);
        self::assertSame(1_000_000, $forecast->undated->lines[0]->amount->minor());
        self::assertEquals(new PlannedInvoice(null, PlannedInvoiceSource::None), $forecast->undated->lines[0]->flow->plannedInvoice);
        self::assertSame(0, $forecast->lowest->minor());
        // The API says where its day comes from.
        $json = $this->json($forecast);
        self::assertSame('none', $json['unbilled_time_default']);
        self::assertIsArray($json['undated']);
        self::assertIsArray($json['undated']['items']);
        self::assertIsArray($json['undated']['items'][0]);
        self::assertSame(['planned_invoice_on' => null, 'planned_invoice_on_source' => 'none'], array_intersect_key($json['undated']['items'][0], ['planned_invoice_on' => 1, 'planned_invoice_on_source' => 1]));
    }

    public function testTheDayOfTheProjectAndTheDueDaysDateTheMoney(): void
    {
        $this->writes->expect(new SetExpectedDateInput(UnbilledTimeFlows::SUBJECT, $this->website->id(), '2027-01-31'));

        $forecast = $this->forecast();
        self::assertTrue($forecast->undated->isEmpty());
        [$line] = $this->unbilledLines($forecast);
        self::assertSame('2027-02-14', $line->flow->expectedOn->format('Y-m-d'));
        self::assertSame(1_000_000, $line->amount->minor());
        self::assertSame(FlowCertainty::Work, $line->flow->certainty);
        self::assertSame([], $line->flow->flags);
        self::assertSame('2027-02', $this->periodOf($forecast, $line)->period->key());
        $item = $this->jsonItem($forecast);
        self::assertSame('2027-02-14', $item['expected_on']);
        self::assertSame('2027-01-31', $item['planned_invoice_on']);
        self::assertSame('project', $item['planned_invoice_on_source']);
        // The project's settings keep the day, and the cash flow keeps no expected date of its own.
        self::assertSame('2027-01-31', self::getContainer()->get(ProjectTimeSettings::class)->unbilledExpectedOn($this->website->id())?->format('Y-m-d'));
        self::assertNull(self::getContainer()->get(CashFlowStore::class)->expectedDate(UnbilledTimeFlows::SUBJECT, $this->website->id()));
    }

    public function testTheDueDaysOfTheClientDateTheMoney(): void
    {
        self::getContainer()->get(PartyInvoicingDefaults::class)->change($this->customer->id(), new InvoicingDefaults(30, Currency::of('CZK'), DocumentLanguage::Czech, PaymentMethod::BankTransfer, false));
        $this->em->flush();
        $this->writes->expect(new SetExpectedDateInput(UnbilledTimeFlows::SUBJECT, $this->website->id(), '2027-01-31'));

        [$line] = $this->unbilledLines($this->forecast());
        self::assertSame('2027-03-02', $line->flow->expectedOn->format('Y-m-d'));
    }

    public function testADayThatIsTodayIsNotLate(): void
    {
        $this->writes->expect(new SetExpectedDateInput(UnbilledTimeFlows::SUBJECT, $this->website->id(), '2026-12-17'));

        [$line] = $this->unbilledLines($this->forecast());
        self::assertSame([], $line->flow->flags);
        self::assertSame('2026-12-31', $line->flow->expectedOn->format('Y-m-d'));
    }

    public function testOneForecastReadsTheTimeOnceForItsDatedAndUndatedFlows(): void
    {
        $flows = self::getContainer()->get(UnbilledTimeFlows::class);
        $today = new \DateTimeImmutable('2026-12-17');
        iterator_to_array($flows->flows($today, new \DateTimeImmutable('2027-12-31'), $today), false);
        $this->logged('2026-12-16', 60);

        // The undated flows of the same forecast are those the dated flows read, once.
        self::assertSame([1_000_000], array_map(static fn ($flow): int => $flow->amount->minor(), iterator_to_array($flows->undatedFlows($today), false)));
        self::assertSame([1_100_000], array_map(static fn ($flow): int => $flow->amount->minor(), iterator_to_array($flows->undatedFlows($today), false)));
    }

    public function testOnlyTheStaffSetTheRule(): void
    {
        $this->signIn($this->guest);
        try {
            $this->writes->unbilledTimeDefault(new SetUnbilledTimeDefaultInput('end_of_month'));
            self::fail('A guest sets no rule of the cash flow.');
        } catch (Refused $refused) {
            self::assertSame('forbidden', $refused->reason());
        }
    }

    public function testTheRuleOfTheFirmInvoicesAtTheEndOfTheMonth(): void
    {
        $this->writes->unbilledTimeDefault(new SetUnbilledTimeDefaultInput('end_of_month'));

        $forecast = $this->forecast();
        self::assertTrue($forecast->undated->isEmpty());
        [$line] = $this->unbilledLines($forecast);
        self::assertSame('2027-01-14', $line->flow->expectedOn->format('Y-m-d'));
        self::assertEquals(new PlannedInvoice(new \DateTimeImmutable('2026-12-31', new \DateTimeZone('Europe/Prague')), PlannedInvoiceSource::Default), $line->flow->plannedInvoice);
        self::assertTrue($this->periodOf($forecast, $line)->period->contains(new \DateTimeImmutable('2027-01-14')));
        self::assertSame('end_of_month', $this->json($forecast)['unbilled_time_default']);
        self::assertSame('default', $this->jsonItem($forecast)['planned_invoice_on_source']);
    }

    public function testTheDayOfTheProjectComesBeforeTheRule(): void
    {
        $this->writes->unbilledTimeDefault(new SetUnbilledTimeDefaultInput('end_of_month'));
        $this->writes->expect(new SetExpectedDateInput(UnbilledTimeFlows::SUBJECT, $this->website->id(), '2027-01-31'));

        [$line] = $this->unbilledLines($this->forecast());
        self::assertSame('2027-02-14', $line->flow->expectedOn->format('Y-m-d'));
        self::assertSame(PlannedInvoiceSource::Project, $line->flow->plannedInvoice?->source);
    }

    public function testTimeStillNotInvoicedAfterItsDayIsOverdueAndTheTimeAfterTheDayWaitsForTheNext(): void
    {
        $this->writes->expect(new SetExpectedDateInput(UnbilledTimeFlows::SUBJECT, $this->website->id(), '2026-12-10'));
        // 1 h logged on the day itself is late too; 2 h logged after it are the next invoice's, without a rule undated.
        $this->logged('2026-12-10', 60);
        $this->logged('2026-12-15', 120);

        $forecast = $this->forecast();
        [$line] = $this->unbilledLines($forecast);
        self::assertSame([FlowFlag::Overdue], $line->flow->flags);
        self::assertSame(1_100_000, $line->amount->minor());
        self::assertSame($forecast->periods[0], $this->periodOf($forecast, $line));
        self::assertSame('2026-12-10', $line->flow->plannedInvoice?->on?->format('Y-m-d'));
        self::assertSame([200_000], array_map(static fn (UndatedLine $undated): int => $undated->amount->minor(), $forecast->undated->lines));

        // With the rule, the time after the day is invoiced at the end of the month.
        $this->writes->unbilledTimeDefault(new SetUnbilledTimeDefaultInput('end_of_month'));
        $lines = $this->unbilledLines($this->forecast());
        self::assertSame([['2026-12-10', 'project', 1_100_000], ['2027-01-14', 'default', 200_000]], array_map(static fn (ForecastLine $dated): array => [$dated->flow->expectedOn->format('Y-m-d'), $dated->flow->plannedInvoice?->source->value, $dated->amount->minor()], $lines));
    }

    public function testInvoicedTimeLeavesTheSourceAndOnlyTheInvoiceIsCounted(): void
    {
        $this->writes->expect(new SetExpectedDateInput(UnbilledTimeFlows::SUBJECT, $this->website->id(), '2026-12-20'));
        $before = $this->forecast();
        self::assertCount(1, $this->unbilledLines($before));

        // Invoiced over the API, by the owner's token with every scope.
        $token = self::getContainer()->get(TokenStorageInterface::class)->getToken();
        self::assertNotNull($token);
        $token->setAttribute(SecurityApiTokenContext::ATTRIBUTE, new ApiTokenGrant($this->owner->user()->id(), '019a0000-0000-7000-8000-000000000001', 'Example', [ApiScope::write()], new \DateTimeImmutable('2026-12-01')));
        self::getContainer()->get(InvoiceTimeHandler::class)->handle(new InvoiceTimeInput($this->customer->id(), '2026-12-01', '2026-12-17'));

        $after = $this->forecast();
        self::assertSame([], $this->unbilledLines($after));
        self::assertTrue($after->undated->isEmpty());
        $invoices = array_values(array_filter($this->lines($after), static fn (ForecastLine $line): bool => InvoiceFlows::KEY === $line->flow->source));
        self::assertCount(1, $invoices);
        self::assertSame(1_000_000, $invoices[0]->amount->minor());
        // The money is counted once: the invoice's, not the time's too.
        self::assertSame(1_000_000, array_sum(array_map(static fn (ForecastLine $line): int => $line->amount->minor(), $this->lines($after))));
        // The day stays for the time logged after the invoice.
        self::assertSame('2026-12-20', self::getContainer()->get(ProjectTimeSettings::class)->unbilledExpectedOn($this->website->id())?->format('Y-m-d'));
    }

    public function testClearingTheDayGivesTheProjectBackToTheRule(): void
    {
        $this->writes->unbilledTimeDefault(new SetUnbilledTimeDefaultInput('end_of_month'));
        $this->writes->expect(new SetExpectedDateInput(UnbilledTimeFlows::SUBJECT, $this->website->id(), '2027-01-31'));

        [$type, $id] = $this->writes->clearExpected(new ClearExpectedDateInput(UnbilledTimeFlows::SUBJECT, $this->website->id()));
        self::assertSame([UnbilledTimeFlows::SUBJECT, $this->website->id()], [$type, $id]);

        [$line] = $this->unbilledLines($this->forecast());
        self::assertSame(PlannedInvoiceSource::Default, $line->flow->plannedInvoice?->source);
        self::assertSame('2027-01-14', $line->flow->expectedOn->format('Y-m-d'));
        self::assertNull(self::getContainer()->get(ProjectTimeSettings::class)->unbilledExpectedOn($this->website->id()));
        // Clearing it again changes nothing.
        $this->writes->clearExpected(new ClearExpectedDateInput(UnbilledTimeFlows::SUBJECT, $this->website->id()));
    }

    public function testTheFilterOfWorkKeepsTheTimeNowInItsPeriods(): void
    {
        $this->writes->expect(new SetExpectedDateInput(UnbilledTimeFlows::SUBJECT, $this->website->id(), '2027-01-31'));

        self::assertCount(1, $this->unbilledLines($this->forecast([FlowCertainty::Work])));
        self::assertSame([], $this->unbilledLines($this->forecast([FlowCertainty::Document])));
    }

    public function testOnlyAProjectThePersonManagesTakesADay(): void
    {
        try {
            $this->writes->expect(new SetExpectedDateInput(UnbilledTimeFlows::SUBJECT, '0190a0a0-0000-7000-8000-000000000009', '2027-01-31'));
            self::fail('A project that does not exist takes no day.');
        } catch (Refused $refused) {
            self::assertSame('not_found', $refused->reason());
        }
    }

    private function logged(string $day, int $minutes): void
    {
        $this->time->log($this->website->id(), null, new \DateTimeImmutable($day), $minutes, billable: true);
    }

    /**
     * @param list<FlowCertainty>|null $certainties
     */
    private function forecast(?array $certainties = null): Forecast
    {
        return self::getContainer()->get(Forecasts::class)->of(certainties: $certainties);
    }

    /**
     * @return list<ForecastLine>
     */
    private function lines(Forecast $forecast): array
    {
        return array_merge(...array_map(static fn (PeriodForecast $period): array => $period->lines, $forecast->periods));
    }

    /**
     * @return list<ForecastLine>
     */
    private function unbilledLines(Forecast $forecast): array
    {
        return array_values(array_filter($this->lines($forecast), static fn (ForecastLine $line): bool => UnbilledTimeFlows::KEY === $line->flow->source));
    }

    private function periodOf(Forecast $forecast, ForecastLine $line): PeriodForecast
    {
        $period = array_find($forecast->periods, static fn (PeriodForecast $period): bool => \in_array($line, $period->lines, true));
        self::assertInstanceOf(PeriodForecast::class, $period);

        return $period;
    }

    /**
     * @return array<string, mixed>
     */
    private function json(Forecast $forecast): array
    {
        $firm = $this->em->getRepository(LegalEntity::class)->findOneBy([]);
        self::assertInstanceOf(LegalEntity::class, $firm);

        return CashFlowJson::forecast($forecast, $firm);
    }

    /**
     * The one item of the unbilled time in the periods of the API.
     *
     * @return array<string, mixed>
     */
    private function jsonItem(Forecast $forecast): array
    {
        $periods = $this->json($forecast)['periods'];
        self::assertIsArray($periods);
        $items = [];
        foreach ($periods as $period) {
            self::assertIsArray($period);
            self::assertIsArray($period['items']);
            foreach ($period['items'] as $item) {
                self::assertIsArray($item);
                if (UnbilledTimeFlows::KEY === $item['source']) {
                    $items[] = $item;
                }
            }
        }
        self::assertCount(1, $items);
        /** @var array<string, mixed> $item */
        $item = $items[0];

        return $item;
    }
}
