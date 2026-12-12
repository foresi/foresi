<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\CashFlow\Application;

use Foresi\CashFlow\Application\BalanceWrites;
use Foresi\CashFlow\Application\CashFlowRefused;
use Foresi\CashFlow\Application\ChangePlannedItemInput;
use Foresi\CashFlow\Application\ChangeScenarioInput;
use Foresi\CashFlow\Application\CreatePlannedItemInput;
use Foresi\CashFlow\Application\CreateScenarioInput;
use Foresi\CashFlow\Application\DeleteScenarioInput;
use Foresi\CashFlow\Application\Forecasts;
use Foresi\CashFlow\Application\PeriodForecast;
use Foresi\CashFlow\Application\RecordCheckpointInput;
use Foresi\CashFlow\Application\Scenarios;
use Foresi\CashFlow\Application\SetMinimumBalanceInput;
use Foresi\CashFlow\Contract\ForecastQuery;
use Foresi\CashFlow\Contract\ForecastRead;
use Foresi\CashFlow\Contract\ForecastReader;
use Foresi\CashFlow\Contract\ReadFlow;
use Foresi\CashFlow\Domain\PlannedItem;
use Foresi\CashFlow\Domain\Scenario;
use Foresi\Shared\Contract\RefusalKind;
use Foresi\Tests\CashFlow\Support\CashFlowTestCase;

/**
 * The scenarios of the plan (ADR 0055): there is always a main one, a
 * scenario is created empty or from another, renamed, moved, made main and
 * deleted, a planned item belongs to every scenario unless it names its own,
 * and the forecast counts only the planned items of the scenario it is for,
 * with other scenarios as comparisons next to it.
 */
final class ScenariosTest extends CashFlowTestCase
{
    public function testTheMainScenarioIsMadeOnceWithTheItemsThatHaveNoneAndShowsAsTheMainPlan(): void
    {
        $scenarios = $this->scenarios()->all();

        self::assertCount(1, $scenarios);
        self::assertTrue($scenarios[0]->isMain());
        self::assertNull($scenarios[0]->name());
        self::assertSame('Hlavní plán', self::getContainer()->get(\Foresi\CashFlow\Infrastructure\ScenarioNames::class)->of($scenarios[0]));
        self::assertSame($scenarios[0]->id(), $this->scenarios()->main()->id());
        self::assertCount(1, $this->scenarios()->all(), 'Asked again, no second one is made.');
    }

    public function testANewItemBelongsToEveryScenarioUnlessItNamesItsOwn(): void
    {
        $main = $this->scenarios()->main();
        $lean = $this->scenario('Lean month');

        $rent = $this->planned();
        $holiday = $this->item('Holiday', [$main->id()]);
        $nowhere = $this->item('Someday', []);

        self::assertEqualsCanonicalizing([$main->id(), $lean->id()], $rent->scenarioIds());
        self::assertSame([$main->id()], $holiday->scenarioIds());
        self::assertSame([], $nowhere->scenarioIds());
    }

    public function testAChangeReplacesTheScenariosOfAnItemAndLeavingThemOutKeepsThem(): void
    {
        $main = $this->scenarios()->main();
        $lean = $this->scenario('Lean month');
        $item = $this->planned();

        $this->writes()->change(new ChangePlannedItemInput($item->id(), scenarioIds: [$lean->id()]));
        self::assertSame([$lean->id()], $item->scenarioIds());
        $this->writes()->change(new ChangePlannedItemInput($item->id(), amount: '9000.00'));
        self::assertSame([$lean->id()], $item->scenarioIds());

        $this->assertRefused('scenario_unknown', 'scenario_ids', fn (): PlannedItem => $this->writes()->change(new ChangePlannedItemInput($item->id(), scenarioIds: [$main->id(), '01937f4e-0000-7000-8000-00000000dead'])));
    }

    public function testAnItemIsInAScenarioOnceAndLeavingOneKeepsTheOthersInOrder(): void
    {
        $main = $this->scenarios()->main();
        $life = $this->scenario('Everyday life');
        $lean = $this->scenario('Lean month');

        $item = $this->item('Groceries', [$main->id(), $life->id(), $main->id(), $lean->id()]);
        self::assertSame([$main->id(), $life->id(), $lean->id()], $item->scenarioIds());

        $item->leave($main->id());
        self::assertSame([$life->id(), $lean->id()], $item->scenarioIds());
        $item->placeIn([$lean->id(), $lean->id(), $main->id()]);
        self::assertSame([$lean->id(), $main->id()], $item->scenarioIds());
    }

    public function testCreatesAScenarioAfterTheOthersEmptyOrWithTheItemsOfAnother(): void
    {
        $main = $this->scenarios()->main();
        $rent = $this->planned();
        $holiday = $this->item('Holiday', [$main->id()]);
        $lean = $this->scenario('Lean month');
        $holiday->leave($lean->id());

        $copy = $this->scenarios()->create(new CreateScenarioInput(' Everyday life ', $main->id()));
        $empty = $this->scenario('Nothing yet');

        self::assertSame('Everyday life', $copy->name());
        self::assertFalse($copy->isMain());
        self::assertSame([0, 1, 2, 3], array_map(static fn (Scenario $scenario): int => $scenario->position(), $this->scenarios()->all()));
        self::assertTrue($rent->belongsTo($copy->id()));
        self::assertTrue($holiday->belongsTo($copy->id()));
        self::assertFalse($rent->belongsTo($empty->id()));
        self::assertCount(3, $this->events('cash-flow.scenario.created'));
        self::assertSame(['scenario_id' => $copy->id(), 'firm_id' => $this->firm->id()], $this->events('cash-flow.scenario.created')[1]);
    }

    public function testRefusesANameThatIsEmptyTooLongOrTaken(): void
    {
        $this->scenario('Lean month');

        $this->assertRefused('name_invalid', 'name', fn (): Scenario => $this->scenario(' '));
        $this->assertRefused('name_invalid', 'name', fn (): Scenario => $this->scenario(str_repeat('ř', Scenario::MAX_NAME + 1)));
        $this->assertRefused('name_taken', null, fn (): Scenario => $this->scenario('LEAN MONTH'), RefusalKind::Conflict);
        $this->assertRefused('not_found', null, fn (): Scenario => $this->scenarios()->create(new CreateScenarioInput('Copy', '01937f4e-0000-7000-8000-00000000dead')), RefusalKind::NotFound);
    }

    public function testANameCountsCharactersAndIsTakenWhateverItsCase(): void
    {
        $this->scenario('Život');

        self::assertSame(str_repeat('Ž', Scenario::MAX_NAME), $this->scenario(str_repeat('Ž', Scenario::MAX_NAME))->name());
        $this->assertRefused('name_invalid', 'name', fn (): Scenario => $this->scenario(str_repeat('Ž', Scenario::MAX_NAME + 1)));
        $this->assertRefused('name_taken', null, fn (): Scenario => $this->scenario('ŽIVOT'), RefusalKind::Conflict);
        self::assertSame(3, $this->scenario('  Lean month  ')->position(), 'After the main one and the two before it.');
    }

    public function testAScenarioNamesItselfWithinItsLength(): void
    {
        $now = new \DateTimeImmutable('2026-11-17 10:00:00');

        self::assertSame('Lean', new Scenario('  Lean  ', 1, false, $now)->name());
        self::assertSame(str_repeat('Ž', Scenario::MAX_NAME), new Scenario(str_repeat('Ž', Scenario::MAX_NAME), 1, false, $now)->name());
        foreach (['   ', str_repeat('Ž', Scenario::MAX_NAME + 1)] as $broken) {
            try {
                new Scenario($broken, 1, false, $now);
                self::fail('Expected the name to be refused.');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testAGuestReadsAndWritesNoScenario(): void
    {
        $main = $this->scenarios()->main();
        $life = $this->scenario('Everyday life');
        $this->signIn($this->guest);

        $this->assertRefused('forbidden', null, fn (): array => $this->scenarios()->all(), RefusalKind::Forbidden);
        $this->assertRefused('forbidden', null, fn (): Scenario => $this->scenarios()->main(), RefusalKind::Forbidden);
        $this->assertRefused('forbidden', null, fn (): Scenario => $this->scenario('Lean month'), RefusalKind::Forbidden);
        $this->assertRefused('forbidden', null, fn (): Scenario => $this->scenarios()->change(new ChangeScenarioInput($life->id(), name: 'Life')), RefusalKind::Forbidden);
        $this->assertRefused('forbidden', null, fn (): string => $this->scenarios()->delete(new DeleteScenarioInput($life->id())), RefusalKind::Forbidden);
        self::assertTrue($main->isMain());
    }

    public function testRenamesMovesAndMakesAnotherScenarioMain(): void
    {
        $main = $this->scenarios()->main();
        $lean = $this->scenario('Lean month');
        $life = $this->scenario('Everyday life');

        $this->scenarios()->change(new ChangeScenarioInput($main->id(), name: 'Must pay'));
        $this->scenarios()->change(new ChangeScenarioInput($life->id(), position: 0));
        $this->scenarios()->change(new ChangeScenarioInput($lean->id(), main: true));

        self::assertSame(['Everyday life', 'Must pay', 'Lean month'], array_map(static fn (Scenario $scenario): ?string => $scenario->name(), $this->scenarios()->all()));
        self::assertSame($lean->id(), $this->scenarios()->main()->id());
        self::assertFalse($main->isMain());
        self::assertSame(['scenario_id' => $lean->id(), 'firm_id' => $this->firm->id(), 'main' => true, 'position' => 2], $this->events('cash-flow.scenario.changed')[2]);
        $this->assertRefused('main_only_true', 'main', fn (): Scenario => $this->scenarios()->change(new ChangeScenarioInput($lean->id(), main: false)));
        $this->assertRefused('position_invalid', 'position', fn (): Scenario => $this->scenarios()->change(new ChangeScenarioInput($lean->id(), position: -1)));
        $this->scenarios()->change(new ChangeScenarioInput($main->id(), name: 'Must pay'));
        self::assertSame('Must pay', $main->name(), 'Its own name again is not taken.');
    }

    public function testDeletingAScenarioKeepsItsItemsInTheOthersButTheMainOneCannotBeDeleted(): void
    {
        $main = $this->scenarios()->main();
        $lean = $this->scenario('Lean month');
        $rent = $this->planned();
        $only = $this->item('Only lean', [$lean->id()]);

        self::assertSame($lean->id(), $this->scenarios()->delete(new DeleteScenarioInput($lean->id())));

        self::assertSame([$main->id()], $rent->scenarioIds());
        self::assertSame([], $only->scenarioIds());
        self::assertCount(1, $this->scenarios()->all());
        self::assertSame([['scenario_id' => $lean->id(), 'firm_id' => $this->firm->id()]], $this->events('cash-flow.scenario.deleted'));
        $this->assertRefused('main_scenario', null, fn (): string => $this->scenarios()->delete(new DeleteScenarioInput($main->id())), RefusalKind::Conflict);
    }

    public function testTheForecastCountsThePlannedItemsOfItsScenarioAndComparesOthers(): void
    {
        $main = $this->scenarios()->main();
        $this->scenarios()->change(new ChangeScenarioInput($main->id(), name: 'Must pay'));
        $life = $this->scenario('Everyday life');
        self::getContainer()->get(BalanceWrites::class)->checkpoint(new RecordCheckpointInput($this->account->id(), '2026-11-16', '50000.00'));
        self::getContainer()->get(BalanceWrites::class)->minimum(new SetMinimumBalanceInput('20000.00'));
        $this->planned(on: '2026-11-20', amount: '10000.00', name: 'Rent');
        $this->item('Holiday', [$life->id()], on: '2026-11-25', amount: '25000.00');
        $this->item('Only a thought', [], on: '2026-11-26', amount: '99000.00');

        $forecast = $this->forecasts()->of(compare: [$life->id(), $main->id()]);

        self::assertSame($main->id(), $forecast->scenarioId);
        $last = $forecast->periods[\count($forecast->periods) - 1] ?? null;
        self::assertInstanceOf(PeriodForecast::class, $last);
        self::assertSame(4000000, $last->closing->minor(), 'Must pay: 50,000 less the rent.');
        self::assertNull($forecast->shortfallOn);
        self::assertCount(1, $forecast->comparisons, 'The scenario of the forecast itself is no comparison.');
        $series = $forecast->comparisons[0];
        self::assertSame($life->id(), $series->scenarioId);
        self::assertCount(\count($forecast->periods), $series->closings);
        self::assertSame(1500000, $series->end->minor(), 'Everyday life: the holiday too.');
        self::assertSame(1500000, $series->lowest->minor());
        self::assertSame('2026-11-25', $series->lowestOn->format('Y-m-d'));
        self::assertSame('2026-11-25', $series->shortfallOn?->format('Y-m-d'));

        $other = $this->forecasts()->of(scenario: $life->id());
        self::assertSame($life->id(), $other->scenarioId);
        self::assertSame(1500000, $other->lowest->minor());
        self::assertSame([], $other->comparisons);
    }

    public function testAComparisonOfTheForecastsOwnScenarioOrTwiceIsLeftOut(): void
    {
        $main = $this->scenarios()->main();
        $life = $this->scenario('Everyday life');

        $forecast = $this->forecasts()->of(compare: [$main->id(), $life->id(), $life->id()]);

        self::assertCount(1, $forecast->comparisons);
        self::assertSame($life->id(), $forecast->comparisons[0]->scenarioId);
    }

    public function testAnItemOfAnotherScenarioDoesNotStopTheFlowsAfterIt(): void
    {
        $main = $this->scenarios()->main();
        $life = $this->scenario('Everyday life');
        self::getContainer()->get(BalanceWrites::class)->checkpoint(new RecordCheckpointInput($this->account->id(), '2026-11-16', '50000.00'));
        $this->item('Holiday', [$life->id()], on: '2026-11-25', amount: '25000.00');
        $this->item('Software', [$main->id()], on: '2026-11-28', amount: '5000.00');

        $forecast = $this->forecasts()->of();

        $last = $forecast->periods[\count($forecast->periods) - 1] ?? null;
        self::assertInstanceOf(PeriodForecast::class, $last);
        self::assertSame(4500000, $last->closing->minor(), 'The main plan: the software, not the holiday.');
    }

    public function testAComparisonStartsFromTheFlowsBeforeItsFirstDay(): void
    {
        $this->scenarios()->main();
        $life = $this->scenario('Everyday life');
        self::getContainer()->get(BalanceWrites::class)->checkpoint(new RecordCheckpointInput($this->account->id(), '2026-11-16', '50000.00'));
        self::getContainer()->get(BalanceWrites::class)->minimum(new SetMinimumBalanceInput('25000.00'));
        // Before the forecast's first day: it is in the opening of the comparison, which is under the minimum from the start.
        $this->item('Deposit', [$life->id()], on: '2026-11-18', amount: '30000.00');
        $this->item('Holiday', [$life->id()], on: '2026-11-25', amount: '5000.00');

        $series = $this->forecasts()->of(from: '2026-11-20', compare: [$life->id()])->comparisons[0];

        self::assertSame('2026-11-20', $series->shortfallOn?->format('Y-m-d'));
        self::assertSame(1500000, $series->lowest->minor());
        self::assertSame('2026-11-25', $series->lowestOn->format('Y-m-d'));
        self::assertSame(1500000, $series->end->minor());
    }

    public function testWithoutAnyScenarioTheForecastKnowsNone(): void
    {
        $this->assertRefused('scenario_unknown', 'scenario', fn (): mixed => $this->forecasts()->of(scenario: '01a26745-5204-7e93-af41-3fe7e6c46168'));
        $this->assertRefused('scenario_unknown', 'compare', fn (): mixed => $this->forecasts()->of(compare: ['01a26745-5204-7e93-af41-3fe7e6c46168']));
    }

    public function testTheForecastRefusesAScenarioItDoesNotKnow(): void
    {
        $this->scenarios()->main();

        $this->assertRefused('scenario_unknown', 'scenario', fn (): mixed => $this->forecasts()->of(scenario: '01937f4e-0000-7000-8000-00000000dead'));
        $this->assertRefused('scenario_unknown', 'compare', fn (): mixed => $this->forecasts()->of(compare: ['01937f4e-0000-7000-8000-00000000dead']));
    }

    public function testOtherModulesReadTheMainScenarioUnlessTheyAskForAnother(): void
    {
        $life = $this->scenario('Everyday life');
        $this->planned(on: '2026-11-20', name: 'Rent');
        $this->item('Holiday', [$life->id()], on: '2026-11-25', amount: '25000.00');
        $reader = self::getContainer()->get(ForecastReader::class);
        $from = new \DateTimeImmutable('2026-11-17', new \DateTimeZone('Europe/Prague'));
        $to = $from->modify('+1 month');

        $labels = static fn (ForecastRead $read): array => array_map(static fn (ReadFlow $flow): ?string => $flow->label, $read->flows);

        self::assertSame(['Rent'], $labels($reader->read(new ForecastQuery($from, $to))));
        self::assertSame(['Rent', 'Holiday'], $labels($reader->read(new ForecastQuery($from, $to, scenario: $life->id()))));
    }

    private function scenarios(): Scenarios
    {
        return self::getContainer()->get(Scenarios::class);
    }

    private function forecasts(): Forecasts
    {
        return self::getContainer()->get(Forecasts::class);
    }

    private function scenario(string $name): Scenario
    {
        return $this->scenarios()->create(new CreateScenarioInput($name));
    }

    /**
     * @param list<string> $scenarioIds
     */
    private function item(string $name, array $scenarioIds, string $on = '2026-11-20', string $amount = '10000.00'): PlannedItem
    {
        return $this->writes()->create(new CreatePlannedItemInput('out', $name, 'owner_draws', $amount, $on, scenarioIds: $scenarioIds));
    }

    private function assertRefused(string $reason, ?string $field, \Closure $work, RefusalKind $kind = RefusalKind::Invalid): void
    {
        try {
            $work();
            self::fail(\sprintf('Expected the refusal %s.', $reason));
        } catch (CashFlowRefused $refused) {
            self::assertSame($reason, $refused->reason(), $refused->getMessage());
            self::assertSame($field, $refused->field());
            self::assertSame($kind, $refused->kind());
        }
    }
}
