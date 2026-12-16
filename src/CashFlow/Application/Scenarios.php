<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\CashFlow\Application;

use Foresi\CashFlow\Contract\Event\ScenarioChanged;
use Foresi\CashFlow\Contract\Event\ScenarioCreated;
use Foresi\CashFlow\Contract\Event\ScenarioDeleted;
use Foresi\CashFlow\Domain\PlannedItem;
use Foresi\CashFlow\Domain\Scenario;
use Foresi\Shared\Application\TransactionalWork;
use Foresi\Shared\Contract\Event\EventRecorder;
use Foresi\Shared\Contract\Operation\Omitted;
use Psr\Clock\ClockInterface;

/**
 * The scenarios of the plan (ADR 0055): reading them, and the writes over the
 * API, MCP and the screens, each in one unit of work with its
 * cash-flow.scenario event. Only the owners and members of the organisation
 * read and write them.
 *
 * There is always a main scenario. The migration makes it; an instance whose
 * schema was built without it, such as a fresh test database, gets it the
 * first time scenarios are asked for, with every planned item in it, as the
 * migration would have done.
 */
final readonly class Scenarios
{
    public function __construct(
        private CashFlowAccess $access,
        private CashFlowStore $store,
        private TransactionalWork $transaction,
        private EventRecorder $events,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return list<Scenario> in their order, the main one among them
     *
     * @throws CashFlowRefused
     */
    public function all(): array
    {
        $this->access->denyUnlessStaff();

        return $this->ensured();
    }

    /**
     * @throws CashFlowRefused
     */
    public function main(): Scenario
    {
        $this->access->denyUnlessStaff();

        return $this->mainOf($this->ensured());
    }

    /**
     * The scenario of this id, the main one when null.
     *
     * @throws CashFlowRefused not found
     */
    private function get(?string $id): Scenario
    {
        $scenarios = $this->ensured();
        if (null === $id) {
            return $this->mainOf($scenarios);
        }
        foreach ($scenarios as $scenario) {
            if ($scenario->id() === $id) {
                return $scenario;
            }
        }

        throw CashFlowRefused::notFound('The organisation has no scenario with this id. Find it with foresi_list_scenarios.');
    }

    /**
     * @throws CashFlowRefused
     */
    public function create(CreateScenarioInput $input): Scenario
    {
        $this->access->denyUnlessStaff();

        return $this->transaction->run(function () use ($input): Scenario {
            $scenarios = $this->ensured();
            $name = $this->name($input->name, $scenarios, null);
            $source = null === $input->copyFrom ? null : $this->get($input->copyFrom);
            $last = array_reduce($scenarios, static fn (int $max, Scenario $scenario): int => max($max, $scenario->position()), -1);
            $scenario = new Scenario($name, $last + 1, false, $this->clock->now());
            $this->store->add($scenario);
            if ($source instanceof Scenario) {
                foreach ($this->store->plannedItems() as $item) {
                    if ($item->belongsTo($source->id())) {
                        $item->addTo($scenario->id());
                    }
                }
            }
            $this->events->record(new ScenarioCreated($scenario->id(), $this->access->firm()->id()));

            return $scenario;
        });
    }

    /**
     * @throws CashFlowRefused
     */
    public function change(ChangeScenarioInput $input): Scenario
    {
        $this->access->denyUnlessStaff();

        return $this->transaction->run(function () use ($input): Scenario {
            $scenarios = $this->ensured();
            $scenario = $this->get($input->scenarioId);
            if (!$input->name instanceof Omitted) {
                $scenario->rename($this->name($input->name, $scenarios, $scenario));
            }
            if (!$input->main instanceof Omitted) {
                if (!$input->main) {
                    throw CashFlowRefused::invalid('main_only_true', 'main', 'Only true is taken: make another scenario the main one instead.');
                }
                foreach ($scenarios as $other) {
                    $other === $scenario ? $other->makeMain() : $other->stopBeingMain();
                }
            }
            if (!$input->position instanceof Omitted) {
                if ($input->position < 0) {
                    throw CashFlowRefused::invalid('position_invalid', 'position', 'The position is counted from 0.');
                }
                $others = array_values(array_filter($scenarios, static fn (Scenario $other): bool => $other !== $scenario));
                array_splice($others, min($input->position, \count($others)), 0, [$scenario]);
                foreach ($others as $position => $each) {
                    $each->moveTo($position);
                }
            }
            $this->events->record(new ScenarioChanged($scenario->id(), $this->access->firm()->id(), $scenario->isMain(), $scenario->position()));

            return $scenario;
        });
    }

    /**
     * @throws CashFlowRefused main_scenario for the main one
     */
    public function delete(DeleteScenarioInput $input): string
    {
        $this->access->denyUnlessStaff();

        return $this->transaction->run(function () use ($input): string {
            $scenario = $this->get($input->scenarioId);
            if ($scenario->isMain()) {
                throw CashFlowRefused::conflict('main_scenario', 'The main scenario cannot be deleted. Make another scenario the main one first (foresi_change_scenario with main true).');
            }
            foreach ($this->store->plannedItems() as $item) {
                $item->leave($scenario->id());
            }
            $this->events->record(new ScenarioDeleted($scenario->id(), $this->access->firm()->id()));
            $this->store->remove($scenario);

            return $scenario->id();
        });
    }

    /**
     * The scenarios a planned item is put in: those named, each of them existing, or every scenario when null.
     *
     * @param list<mixed>|null $ids
     *
     * @return list<string>
     *
     * @throws CashFlowRefused scenario_unknown
     */
    public function idsFor(?array $ids): array
    {
        $known = array_map(static fn (Scenario $scenario): string => $scenario->id(), $this->ensured());
        if (null === $ids) {
            return $known;
        }
        $chosen = [];
        foreach ($ids as $id) {
            if (!\is_string($id) || !\in_array($id, $known, true)) {
                throw CashFlowRefused::invalid('scenario_unknown', 'scenario_ids', 'scenario_ids lists ids of scenarios of the firm; find them with foresi_list_scenarios.');
            }
            $chosen[] = $id;
        }

        return array_values(array_unique($chosen));
    }

    /**
     * The scenarios, with the main one made first when there is none yet.
     *
     * @return list<Scenario>
     */
    private function ensured(): array
    {
        $scenarios = $this->store->scenarios();
        if ([] !== $scenarios) {
            return $scenarios;
        }

        return $this->transaction->run(function (): array {
            $main = new Scenario(null, 0, true, $this->clock->now());
            $this->store->add($main);
            foreach ($this->store->plannedItems() as $item) {
                if ([] === $item->scenarioIds()) {
                    $item->addTo($main->id());
                }
            }
            $this->store->flush();

            return [$main];
        });
    }

    /**
     * @param list<Scenario> $scenarios
     */
    private function mainOf(array $scenarios): Scenario
    {
        foreach ($scenarios as $scenario) {
            if ($scenario->isMain()) {
                return $scenario;
            }
        }

        // Never without a main one, but the first one stands in rather than failing.
        return $scenarios[0];
    }

    /**
     * @param list<Scenario> $scenarios
     *
     * @throws CashFlowRefused
     */
    private function name(string $name, array $scenarios, ?Scenario $self): string
    {
        $name = trim($name);
        if ('' === $name || mb_strlen($name) > Scenario::MAX_NAME) {
            throw CashFlowRefused::invalid('name_invalid', 'name', \sprintf('A scenario has a name of 1 to %d characters.', Scenario::MAX_NAME));
        }
        foreach ($scenarios as $scenario) {
            if ($scenario !== $self && null !== $scenario->name() && mb_strtolower($scenario->name()) === mb_strtolower($name)) {
                throw CashFlowRefused::conflict('name_taken', 'Another scenario has this name.');
            }
        }

        return $name;
    }

    /**
     * Whether an item counts in a scenario: included, and one of its items.
     */
    public static function counts(PlannedItem $item, Scenario $scenario): bool
    {
        return $item->isIncluded() && $item->belongsTo($scenario->id());
    }
}
