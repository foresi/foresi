<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Timesheet\Application;

use Foresi\Shared\Domain\Currency;
use Foresi\Shared\Domain\Money;
use Foresi\Timesheet\Application\TimeEntryRow;
use Foresi\Timesheet\Application\TimeQueries;
use Foresi\Timesheet\Application\TimeRates;
use Foresi\Timesheet\Application\TimeReportFilter;
use Foresi\Timesheet\Application\UnbilledProject;
use Foresi\Timesheet\Application\UnbilledTime;
use Foresi\Timesheet\Application\ValuedTime;
use PHPUnit\Framework\TestCase;

/**
 * The time waiting to be invoiced (ADR 0057): only billable time not invoiced
 * and finished, valued with the rates of all of it asked at once.
 */
final class UnbilledTimeTest extends TestCase
{
    /** @var list<TimeReportFilter> the filters the report was read with */
    private array $read = [];

    /** @var list<array<string, list<string>>> the people the rates were asked for */
    private array $asked = [];

    public function testOnlyBillableTimeNotInvoicedIsRead(): void
    {
        $unbilled = $this->unbilled([$this->entry('e1', 'p1', 'm1', 60)]);

        self::assertSame([], $unbilled->entries(new TimeReportFilter(null, null, billable: false)));
        self::assertSame([], $unbilled->entries(new TimeReportFilter(null, null, invoiced: true)));
        self::assertSame([], $this->read(), 'a filter that holds no unbilled time reads nothing');

        $from = new \DateTimeImmutable('2026-12-01');
        self::assertCount(1, $unbilled->entries(new TimeReportFilter($from, null, 'p1', 'c1', 'm1', true, false, text: 'audit')));
        self::assertCount(1, $unbilled->entries(new TimeReportFilter(null, null)));
        self::assertSame([[$from, 'p1', 'c1', 'm1', true, false, 'audit'], [null, null, null, null, true, false, '']], array_map(
            static fn (TimeReportFilter $filter): array => [$filter->from, $filter->projectId, $filter->clientId, $filter->membershipId, $filter->billable, $filter->invoiced, $filter->text],
            $this->read(),
        ));
    }

    /**
     * @return list<TimeReportFilter>
     */
    private function read(): array
    {
        return $this->read;
    }

    public function testTheRatesOfAllTheTimeAreAskedOnceAndARunningTimerIsLeftOut(): void
    {
        $unbilled = $this->unbilled([
            $this->entry('e1', 'p1', 'm1', 60),
            $this->entry('e2', 'p1', 'm2', 30),
            $this->entry('e3', 'p1', 'm1', 15),
            $this->entry('e4', 'p2', 'm1', null),
            $this->entry('e5', 'p3', 'm2', 45),
        ]);

        $entries = $unbilled->entries(new TimeReportFilter(null, null));

        self::assertSame([['p1' => ['m1', 'm2'], 'p3' => ['m2']]], $this->asked);
        self::assertSame([['e1', 100_000], ['e2', null], ['e3', 100_000], ['e5', 80_000]], array_map(
            static fn (ValuedTime $time): array => [$time->entry->id, $time->rate?->minor()],
            $entries,
        ));
    }

    public function testNoTimeAsksForNoRates(): void
    {
        self::assertSame([], $this->unbilled([$this->entry('e1', 'p1', 'm1', null)])->byProject(new TimeReportFilter(null, null)));
        self::assertSame([], $this->asked);
    }

    public function testTheProjectsAreByNameAndThenById(): void
    {
        $unbilled = $this->unbilled([
            $this->entry('e1', 'p9', 'm1', 60, 'Website', '2026-12-01'),
            $this->entry('e2', 'p1', 'm1', 30, 'Website', '2026-12-02'),
            $this->entry('e3', 'p5', 'm1', 15, 'audit', '2026-12-03'),
            $this->entry('e4', 'p9', 'm1', 45, 'Website', '2026-12-04'),
        ]);

        $projects = $unbilled->byProject(new TimeReportFilter(null, null));

        self::assertSame([
            ['p5', 'audit', 'c-p5', 'Client of p5', 15, '2026-12-03', '2026-12-03'],
            ['p1', 'Website', 'c-p1', 'Client of p1', 30, '2026-12-02', '2026-12-02'],
            ['p9', 'Website', 'c-p9', 'Client of p9', 105, '2026-12-01', '2026-12-04'],
        ], array_map(static fn (UnbilledProject $project): array => [
            $project->projectId,
            $project->projectName,
            $project->clientId,
            $project->clientName,
            $project->value->minutes,
            $project->firstWorkedOn->format('Y-m-d'),
            $project->lastWorkedOn->format('Y-m-d'),
        ], $projects));
    }

    /**
     * @param list<TimeEntryRow> $entries
     */
    private function unbilled(array $entries): UnbilledTime
    {
        $time = self::createStub(TimeQueries::class);
        $time->method('reportEntries')->willReturnCallback(function (TimeReportFilter $filter) use ($entries): array {
            $this->read[] = $filter;

            return $entries;
        });
        $rates = self::createStub(TimeRates::class);
        $rates->method('rates')->willReturnCallback($this->rates(...));

        return new UnbilledTime($time, $rates);
    }

    /**
     * @param array<string, list<string>> $people
     *
     * @return array<string, array<string, Money>>
     */
    private function rates(array $people): array
    {
        $this->asked[] = $people;

        return ['p1' => ['m1' => Money::of('1000', Currency::of('CZK'))], 'p3' => ['m2' => Money::of('800', Currency::of('CZK'))]];
    }

    private function entry(string $id, string $projectId, string $membershipId, ?int $minutes, string $projectName = 'Project', string $day = '2026-12-01'): TimeEntryRow
    {
        return new TimeEntryRow($id, $projectId, $projectName, null, null, $membershipId, 'Person', new \DateTimeImmutable($day), $minutes, null, null, '', true, null === $minutes, false, false, 'Client of '.$projectId, clientId: 'c-'.$projectId);
    }
}
