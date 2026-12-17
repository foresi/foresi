<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Shared\Contract\Privacy;

use Foresi\Shared\Contract\Privacy\ErasureContext;
use PHPUnit\Framework\TestCase;

/**
 * The context of an erasure carries the owner's choices and the work left for
 * after the erasure is stored.
 */
final class ErasureContextTest extends TestCase
{
    public function testItDeletesOnlyTheRecordsTheOwnerChose(): void
    {
        $context = new ErasureContext('request', new \DateTimeImmutable('2026-12-16 10:00'), [['attachment', 'a1'], ['firm_mail_server', 's1']]);

        self::assertTrue($context->deletes('attachment', 'a1'));
        self::assertTrue($context->deletes('firm_mail_server', 's1'));
        self::assertFalse($context->deletes('attachment', 's1'), 'The kind and the id together name a record.');
        self::assertFalse($context->deletes('attachment', 'a2'));
        self::assertFalse(new ErasureContext('request', new \DateTimeImmutable('2026-12-16 10:00'))->deletes('attachment', 'a1'));
    }

    public function testTheWorkAfterwardsKeepsItsOrder(): void
    {
        $context = new ErasureContext('request', new \DateTimeImmutable('2026-12-16 10:00'));
        $first = static function (): void {};
        $second = static function (): void {};

        $context->afterwards($first);
        $context->afterwards($second);

        self::assertSame([$first, $second], $context->workAfterwards());
    }
}
