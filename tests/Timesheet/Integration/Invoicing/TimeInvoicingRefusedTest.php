<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Timesheet\Integration\Invoicing;

use Foresi\Timesheet\Integration\Invoicing\TimeInvoicingRefused;
use PHPUnit\Framework\TestCase;

final class TimeInvoicingRefusedTest extends TestCase
{
    public function testARefusalSaysWhy(): void
    {
        $refusal = new TimeInvoicingRefused('rate_missing');

        self::assertSame('rate_missing', $refusal->reason);
        self::assertSame('rate_missing', $refusal->reason());
        self::assertSame(\Foresi\Shared\Contract\RefusalKind::Conflict, $refusal->kind());
        self::assertSame('owner_only', new TimeInvoicingRefused('not_allowed')->reason());
    }

    public function testOnlyKnownReasonsAreGiven(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new TimeInvoicingRefused('whatever');
    }
}
