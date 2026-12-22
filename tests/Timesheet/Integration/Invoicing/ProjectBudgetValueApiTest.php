<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Timesheet\Integration\Invoicing;

use Foresi\Identity\Domain\ApiScope;
use Foresi\Tests\Timesheet\Support\ProjectBudgetApiTestCase;

/**
 * What the hours left of each project are worth over REST and MCP (ADR 0067), for an owner whose
 * token has hourly_rates:read: the rate invoicing would take now times the hours left, never below
 * zero. The rates come from Invoicing, so the test runs only with it.
 */
final class ProjectBudgetValueApiTest extends ProjectBudgetApiTestCase
{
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
}
