<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Audit\Application;

use Foresi\Audit\Application\AuditSteps;
use Foresi\Audit\Domain\ActorKind;
use Foresi\Audit\Domain\AuditAction;
use Foresi\Audit\Domain\AuditEntry;
use PHPUnit\Framework\TestCase;

/**
 * The entries of a log as steps: one correlation is one step, and, where
 * asked for, so is a save without one that wrote several entities.
 */
final class AuditStepsTest extends TestCase
{
    private const string USER = '0192f1a4-0000-7000-8000-0000000000a1';
    private const string OTHER = '0192f1a4-0000-7000-8000-0000000000a2';

    public function testNoEntriesMakeNoSteps(): void
    {
        self::assertSame([], AuditSteps::of([]));
        self::assertSame([], AuditSteps::ofSaves([]));
    }

    public function testConsecutiveEntriesOfOneCorrelationMakeOneStep(): void
    {
        $entries = [
            $this->entry('Record', correlation: 'work:1'),
            // Also of another time, another person and the same entity.
            $this->entry('Record', at: '2026-11-02 10:00:00', user: self::OTHER, correlation: 'work:1'),
            $this->entry('Fields', correlation: 'work:2'),
            $this->entry('Record', correlation: 'work:1'),
        ];

        $this->assertSteps([2, 1, 1], $entries);
        self::assertSame(AuditSteps::ofSaves($entries), AuditSteps::of($entries));
    }

    public function testAnEntryWithoutACorrelationIsAStepOfItsOwnUnlessSavesAreAskedFor(): void
    {
        $entries = [$this->entry('Record'), $this->entry('Fields')];

        self::assertSame([[$entries[0]], [$entries[1]]], AuditSteps::of($entries));
        self::assertSame([$entries], AuditSteps::ofSaves($entries));
    }

    public function testEntriesWithoutACorrelationMakeOneStepWhenTheyAreOneSave(): void
    {
        $this->assertSteps([3], [
            $this->entry('Record'),
            $this->entry('Fields', at: '2026-11-01 10:00:00.900000'),
            $this->entry('Record', id: 'b'),
        ]);
    }

    public function testEntriesWithoutACorrelationStayApartWhenTheyAreNotOneSave(): void
    {
        // The same entity again, even when another was saved between.
        $this->assertSteps([1, 1], [$this->entry('Record'), $this->entry('Record')]);
        $this->assertSteps([2, 1], [$this->entry('Record'), $this->entry('Fields'), $this->entry('Record')]);
        // Another second, another person, the application's own work.
        $this->assertSteps([1, 1], [$this->entry('Record'), $this->entry('Fields', at: '2026-11-01 10:00:01')]);
        $this->assertSteps([1, 1], [$this->entry('Record'), $this->entry('Fields', user: self::OTHER)]);
        $this->assertSteps([1, 1], [$this->entry('Record'), $this->entry('Fields', user: null)]);
        // One of the two has a correlation.
        $this->assertSteps([1, 1, 1], [$this->entry('Record'), $this->entry('Fields', correlation: 'work:1'), $this->entry('Record', id: 'b')]);
    }

    /**
     * @param list<int>        $sizes
     * @param list<AuditEntry> $entries
     */
    private function assertSteps(array $sizes, array $entries): void
    {
        $steps = AuditSteps::ofSaves($entries);

        self::assertSame($sizes, array_map(\count(...), $steps));
        self::assertSame($entries, array_merge(...$steps), 'Every entry once, in its order.');
    }

    private function entry(string $class, string $id = 'a', string $at = '2026-11-01 10:00:00', ?string $user = self::USER, ?string $correlation = null): AuditEntry
    {
        return new AuditEntry($class, $id, AuditAction::Updated, ['name' => ['A', 'B']], $user, ActorKind::User, new \DateTimeImmutable($at), $correlation);
    }
}
