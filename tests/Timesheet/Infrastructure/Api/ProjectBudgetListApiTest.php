<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Timesheet\Infrastructure\Api;

use Foresi\Identity\Domain\ApiScope;
use Foresi\Tests\Timesheet\Support\ProjectBudgetApiTestCase;
use Foresi\Work\Application\ManageProjects;

/**
 * The time budgets of the projects side by side over REST and MCP (ADR 0067): the hours for
 * anyone of the organisation with projects:read, never the rate or what the hours left are worth
 * without hourly_rates:read. The value is ProjectBudgetValueApiTest's: the rates come from
 * Invoicing.
 */
final class ProjectBudgetListApiTest extends ProjectBudgetApiTestCase
{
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
}
