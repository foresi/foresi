<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Shared\Contract\Privacy;

use Foresi\Shared\Contract\Privacy\FoundBy;
use Foresi\Shared\Contract\Privacy\FoundRecord;
use Foresi\Shared\Contract\Privacy\FoundRecords;
use PHPUnit\Framework\TestCase;

final class FoundRecordsTest extends TestCase
{
    public function testKeepsEachRecordOnceWithTheFirstReason(): void
    {
        $byContact = new FoundRecord('invoice', 'i1', FoundBy::Contact);
        $found = new FoundRecords(
            $byContact,
            new FoundRecord('invoice', 'i1', FoundBy::EmailAddress),
            new FoundRecord('payment', 'i1', FoundBy::Contact),
            new FoundRecord('invoice', 'i2', FoundBy::Mention),
        );

        self::assertCount(3, $found);
        self::assertSame($byContact, $found->all()[0]);
        self::assertSame(['i1', 'i2'], array_map(static fn (FoundRecord $record): string => $record->id, $found->of('invoice')));
        self::assertSame([], $found->of('task'));
        self::assertFalse($found->isEmpty());
        self::assertTrue(new FoundRecords()->isEmpty());
    }

    public function testARecordHasAKindAndAnId(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new FoundRecord('invoice', '', FoundBy::Contact);
    }

    public function testARecordHasAKind(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new FoundRecord('', 'i1', FoundBy::Contact);
    }
}
