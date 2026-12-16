<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Deals\Integration\Timesheet\Ui;

use Foresi\Deals\Application\Api\AddDealLineInput;
use Foresi\Deals\Application\Api\LoseDealInput;
use Foresi\Deals\Application\Api\ReopenDealInput;
use Foresi\Deals\Domain\Deal;
use Foresi\Deals\Domain\DealLine;
use Foresi\Deals\Integration\Work\Ui\DealProjectFacts;
use Foresi\Shared\Domain\Currency;
use Foresi\Shared\Domain\Money;
use Foresi\Tests\Deals\Support\SalesTestCase;
use Foresi\Timesheet\Application\ProjectTimeSettings;
use Foresi\Work\Application\ManageProjects;
use Foresi\Work\Contract\ProjectSlots;
use Foresi\Work\Domain\Project;

/**
 * The header of a project names the deal whose hourly line gives its rate, a
 * screen: only while the deal is open or won.
 */
final class DealProjectFactsTest extends SalesTestCase
{
    private Project $dud;

    protected function setUp(): void
    {
        parent::setUp();
        $projects = self::getContainer()->get(ManageProjects::class);
        $this->dud = $projects->create('DUD', $this->client->id());
        self::getContainer()->get(ProjectTimeSettings::class)->setHourlyRate($this->dud->id(), Money::of('1000', Currency::of('CZK')));
    }

    public function testTheProjectHeaderNamesTheDealWhileItGivesTheRate(): void
    {
        $deal = $this->deal('DUD');
        $this->hourly($deal, $this->dud->id());
        $facts = self::getContainer()->get(DealProjectFacts::class);
        $context = ['projectId' => $this->dud->id(), 'clientId' => $this->client->id(), 'return' => '/projects/'.$this->dud->id()];

        $items = [...$facts->items(ProjectSlots::HEADER_FACTS, $context)];
        self::assertCount(1, $items);
        self::assertSame(['DUD', 'DUD development'], [$items[0]->data['deal'], $items[0]->data['line']]);
        self::assertSame([], [...$facts->items(ProjectSlots::SECTIONS, $context)], 'another slot');

        $this->deals()->lose(new LoseDealInput($deal->id(), $this->reasons['price']->id()));
        self::assertSame([], [...$facts->items(ProjectSlots::HEADER_FACTS, $context)], 'a lost deal gives no rate');
        $this->deals()->reopen(new ReopenDealInput($deal->id()));

        $this->signIn($this->guest);
        self::assertSame([], [...$facts->items(ProjectSlots::HEADER_FACTS, $context)], 'a guest works with no deals');
    }

    private function hourly(Deal $deal, ?string $projectId): DealLine
    {
        return $this->lines()->add(new AddDealLineInput($deal->id(), name: 'DUD development', unitPrice: '1200.00', billingKind: 'time_based', projectId: $projectId));
    }
}
