<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Timesheet\Infrastructure\Api;

use Foresi\Identity\Application\ManageApiTokens;
use Foresi\Identity\Domain\ApiScope;
use Foresi\Shared\Domain\Currency;
use Foresi\Shared\Domain\Money;
use Foresi\Tests\Timesheet\Support\LogsTime;
use Foresi\Tests\Work\Infrastructure\Api\WorkApiTestCase;
use Foresi\Timesheet\Application\ProjectBudgets;
use Foresi\Timesheet\Application\ProjectTimeSettings;
use Foresi\Timesheet\Domain\ProjectBudgetChange;
use Foresi\Work\Application\ManageProjects;
use Foresi\Work\Domain\Project;

/**
 * The time budgets of the projects side by side over REST and MCP (ADR 0067): the hours for
 * anyone of the organisation with projects:read, the rate and what the hours left are worth only
 * for an owner whose token has hourly_rates:read.
 */
final class ProjectBudgetListApiTest extends WorkApiTestCase
{
    use LogsTime;

    private Project $pilot;
    private Project $dashboard;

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

    public function testAnOwnerReadsWhatTheHoursLeftAreWorth(): void
    {
        $token = $this->ownerToken([ApiScope::from('projects:read'), ApiScope::from('hourly_rates:read')]);
        $this->get('/api/v1/project-budgets', secret: $token);
        self::assertResponseIsSuccessful();

        self::assertSame(['Dashboard', 'Pilot'], array_column((array) $this->at('data', 'projects'), 'project_name'));
        $dashboard = $this->budget(0);
        self::assertEquals([100, 100, 0, 100, false], [$dashboard['hours'], $dashboard['used_hours'], $dashboard['left_hours'], $dashboard['used_percent'], $dashboard['over_budget']]);
        self::assertSame(['amount_minor' => 0, 'currency' => 'CZK', 'minor_units' => 2], $dashboard['left_amount']);
        $pilot = $this->budget(1);
        self::assertSame(['amount_minor' => 95_000, 'currency' => 'CZK', 'minor_units' => 2], $pilot['rate']);
        self::assertSame(['amount_minor' => 4_750_000, 'currency' => 'CZK', 'minor_units' => 2], $pilot['left_amount']);
        self::assertSame([['amount_minor' => 4_750_000, 'currency' => 'CZK', 'minor_units' => 2]], $this->at('data', 'total', 'left_amounts'));
        self::assertEquals(150, $this->at('data', 'total', 'hours'));

        // MCP answers as REST.
        $this->writer = $token;
        self::assertSame($this->json()['data'], self::in($this->mcpTool('foresi_list_project_budgets', []), 'structuredContent', 'data'));
    }

    public function testTheHoursWithoutTheRatesForAnyoneElse(): void
    {
        // An owner's token without hourly_rates:read, and a member, read the hours only.
        foreach ([$this->ownerToken([ApiScope::from('projects:read')]), $this->secret] as $token) {
            $this->get('/api/v1/project-budgets', secret: $token);
            self::assertResponseIsSuccessful();
            self::assertCount(2, (array) $this->at('data', 'projects'));
            $pilot = $this->budget(1);
            self::assertArrayNotHasKey('rate', $pilot);
            self::assertArrayNotHasKey('left_amount', $pilot);
            self::assertArrayNotHasKey('left_amounts', (array) $this->at('data', 'total'));
            self::assertEquals(50, $pilot['left_hours']);
        }
    }

    public function testTheFilters(): void
    {
        $token = $this->ownerToken([ApiScope::from('projects:read')]);
        $this->get('/api/v1/project-budgets', ['project_id' => $this->pilot->id()], $token);
        self::assertSame(['Pilot'], array_column((array) $this->at('data', 'projects'), 'project_name'));

        $this->as(fn () => self::getContainer()->get(ManageProjects::class)->archive($this->pilot->id()));
        $this->get('/api/v1/project-budgets', secret: $token);
        self::assertSame(['Dashboard'], array_column((array) $this->at('data', 'projects'), 'project_name'));
        $this->get('/api/v1/project-budgets', ['archived' => 'true'], $token);
        self::assertSame(['Dashboard', 'Pilot'], array_column((array) $this->at('data', 'projects'), 'project_name'));
        $this->get('/api/v1/project-budgets', ['over' => 'true'], $token);
        self::assertSame([], $this->at('data', 'projects'));

        $this->get('/api/v1/project-budgets', ['project_id' => 'pilot'], $token);
        self::assertResponseStatusCodeSame(400);
        $this->get('/api/v1/project-budgets', ['over' => 'maybe'], $token);
        self::assertResponseStatusCodeSame(400);
    }

    /**
     * The budget of the answer at a position, by the projects' names.
     *
     * @return array<array-key, mixed>
     */
    private function budget(int $position): array
    {
        $budget = $this->at('data', 'projects', $position);
        self::assertIsArray($budget);

        return $budget;
    }

    /**
     * @param list<ApiScope> $scopes
     */
    private function ownerToken(array $scopes): string
    {
        return $this->flushed(fn (): string => self::getContainer()->get(ManageApiTokens::class)->issueAsOperator($this->owner->id(), 'Budgets', $scopes)->secret);
    }
}
