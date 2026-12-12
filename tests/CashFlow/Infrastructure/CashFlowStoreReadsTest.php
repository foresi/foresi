<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\CashFlow\Infrastructure;

use Doctrine\Bundle\DoctrineBundle\Middleware\BacktraceDebugDataHolder;
use Foresi\CashFlow\Domain\Scenario;
use Foresi\CashFlow\Infrastructure\Doctrine\DoctrineCashFlowStore;
use Foresi\Tests\CashFlow\Support\CashFlowTestCase;
use Foresi\Tests\CashFlow\Support\PairingFixtures;

/**
 * The planned items and the scenarios are read once a request, and again once one is added,
 * removed or the entity manager is cleared (ADR 0055).
 */
final class CashFlowStoreReadsTest extends CashFlowTestCase
{
    private DoctrineCashFlowStore $store;
    private BacktraceDebugDataHolder $queries;

    protected function setUp(): void
    {
        parent::setUp();
        $this->store = self::getContainer()->get(DoctrineCashFlowStore::class);
        $this->queries = self::getContainer()->get('doctrine.debug_data_holder');
    }

    public function testReadsThePlannedItemsAndTheScenariosOnceARequest(): void
    {
        $this->store->plannedItems();
        $this->store->scenarios();
        $this->queries->reset();

        $this->store->plannedItems();
        $this->store->scenarios();

        self::assertSame([], $this->queries->getData()['default'] ?? []);
    }

    public function testReadsThemAgainOnceOneIsAdded(): void
    {
        self::assertSame([], $this->store->plannedItems());
        self::assertSame([], $this->store->scenarios());

        $item = PairingFixtures::item('Rent');
        $scenario = new Scenario('Hire', 0, true, new \DateTimeImmutable('2026-11-17 10:00:00'));
        $this->store->add($item);
        $this->store->add($scenario);
        $this->em->flush();

        self::assertSame([$item], $this->store->plannedItems());
        self::assertSame([$scenario], $this->store->scenarios());
    }

    public function testLeavesOutOneRemovedAndReadsThemAgainAfterAClear(): void
    {
        $kept = new Scenario('Kept', 0, true, new \DateTimeImmutable('2026-11-17 10:00:00'));
        $gone = new Scenario('Gone', 1, false, new \DateTimeImmutable('2026-11-17 10:00:00'));
        $this->store->add($kept);
        $this->store->add($gone);
        $this->em->flush();
        self::assertCount(2, $this->store->scenarios());

        $this->store->remove($gone);
        $this->em->flush();
        self::assertSame([$kept], $this->store->scenarios());

        $this->em->clear();
        $read = $this->store->scenarios();

        self::assertSame(['Kept'], array_map(static fn (Scenario $scenario): ?string => $scenario->name(), $read));
        self::assertTrue($this->em->contains($read[0]));
    }

    public function testSortsAScenarioMovedInTheRequestByItsNewPositionThenByWhenItWasMade(): void
    {
        $first = new Scenario('First', 0, true, new \DateTimeImmutable('2026-11-17 10:00:00'));
        $second = new Scenario('Second', 1, false, new \DateTimeImmutable('2026-11-17 09:00:00'));
        $this->store->add($first);
        $this->store->add($second);
        $this->em->flush();
        self::assertSame([$first, $second], $this->store->scenarios());

        $second->moveTo(0);

        self::assertSame([$second, $first], $this->store->scenarios());
    }

    public function testAResetReadsThemAgain(): void
    {
        $this->store->plannedItems();
        $this->store->scenarios();
        $this->store->reset();
        $this->queries->reset();

        $this->store->plannedItems();
        $this->store->scenarios();

        self::assertCount(2, $this->queries->getData()['default'] ?? []);
    }
}
