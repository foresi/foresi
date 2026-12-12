<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\CashFlow\Infrastructure\Api\Operation;

use Foresi\CashFlow\Application\CashFlowStore;
use Foresi\CashFlow\Domain\PlannedItem;
use Foresi\CashFlow\Domain\Scenario;
use Foresi\CashFlow\Infrastructure\Api\CashFlowApiController;
use Foresi\CashFlow\Infrastructure\Api\CashFlowJson;
use Foresi\CashFlow\Infrastructure\ScenarioNames;
use Foresi\Shared\Contract\Operation\OperationOutput;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * What a scenario operation answers: the scenario as the list reads it.
 */
final readonly class ScenarioAnswer
{
    public function __construct(private ScenarioNames $names, private CashFlowStore $store, private UrlGeneratorInterface $urls)
    {
    }

    public function of(Scenario $scenario, string $summary, bool $created = false): OperationOutput
    {
        $name = $this->names->of($scenario);

        return new OperationOutput(
            CashFlowJson::scenario($scenario, $name, $this->count($scenario)),
            \sprintf($summary, $name),
            $created ? $this->urls->generate(CashFlowApiController::SCENARIOS) : null,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function row(Scenario $scenario): array
    {
        return CashFlowJson::scenario($scenario, $this->names->of($scenario), $this->count($scenario));
    }

    private function count(Scenario $scenario): int
    {
        return \count(array_filter($this->store->plannedItems(), static fn (PlannedItem $item): bool => $item->belongsTo($scenario->id())));
    }
}
