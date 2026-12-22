<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Timesheet\Support;

use Foresi\Identity\Application\ManageApiTokens;
use Foresi\Identity\Domain\ApiScope;
use Foresi\Shared\Domain\Currency;
use Foresi\Shared\Domain\Money;
use Foresi\Tests\Work\Infrastructure\Api\WorkApiTestCase;
use Foresi\Timesheet\Application\ProjectBudgets;
use Foresi\Timesheet\Application\ProjectTimeSettings;
use Foresi\Timesheet\Domain\ProjectBudgetChange;
use Foresi\Work\Domain\Project;

/**
 * Two projects with time budgets for the tests of the budgets list over REST and MCP (ADR 0067):
 * Pilot, 50 h approved and nothing logged at 950 CZK, and Dashboard, 100 h approved and all of
 * it logged at 1,200 CZK.
 */
abstract class ProjectBudgetApiTestCase extends WorkApiTestCase
{
    use LogsTime;

    protected Project $pilot;
    protected Project $dashboard;

    protected function setUp(): void
    {
        parent::setUp();
        // 50 h approved, nothing logged, at 950 CZK; 100 h approved and all of it logged, at 1,200 CZK.
        $this->pilot = $this->project('Pilot');
        $this->dashboard = $this->project('Dashboard');
        $this->as(function (): void {
            $settings = self::getContainer()->get(ProjectTimeSettings::class);
            $settings->setHourlyRate($this->pilot->id(), Money::of('950', Currency::of('CZK')));
            $settings->setHourlyRate($this->dashboard->id(), Money::of('1200', Currency::of('CZK')));
        });
        $this->as(fn (): ProjectBudgetChange => self::getContainer()->get(ProjectBudgets::class)->add($this->pilot->id(), 3_000));
        $this->as(fn (): ProjectBudgetChange => self::getContainer()->get(ProjectBudgets::class)->add($this->dashboard->id(), 6_000));
        foreach (range(1, 8) as $day) {
            $this->logged($this->dashboard, null, 720);
        }
        $this->logged($this->dashboard, null, 240);
    }

    /**
     * The budget of the answer at a position, by the projects' names.
     *
     * @return array<array-key, mixed>
     */
    protected function budget(int $position): array
    {
        $budget = $this->at('data', 'projects', $position);
        self::assertIsArray($budget);

        return $budget;
    }

    /**
     * @param list<ApiScope> $scopes
     */
    protected function ownerToken(array $scopes): string
    {
        return $this->flushed(fn (): string => self::getContainer()->get(ManageApiTokens::class)->issueAsOperator($this->owner->id(), 'Budgets', $scopes)->secret);
    }
}
