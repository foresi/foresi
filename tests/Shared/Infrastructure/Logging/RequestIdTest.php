<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Shared\Infrastructure\Logging;

use Foresi\Shared\Infrastructure\Logging\RequestId;
use Monolog\Level;
use Monolog\LogRecord;
use PHPUnit\Framework\TestCase;

final class RequestIdTest extends TestCase
{
    public function testEveryRecordOfARequestCarriesTheSameReference(): void
    {
        $id = new RequestId();

        $first = $id($this->record());
        $second = $id($this->record());

        self::assertMatchesRegularExpression('/^[0-9a-f]{12}$/', $id->value());
        self::assertSame($id->value(), $first->extra['request_id']);
        self::assertSame($id->value(), $second->extra['request_id']);
    }

    public function testTheNextRequestGetsANewReference(): void
    {
        $id = new RequestId();
        $before = $id->value();

        $id->reset();

        self::assertNotSame($before, $id->value());
    }

    public function testTheOtherExtrasStay(): void
    {
        $record = new RequestId()($this->record(['channel' => 'app']));

        self::assertSame('app', $record->extra['channel']);
    }

    /**
     * @param array<string, mixed> $extra
     */
    private function record(array $extra = []): LogRecord
    {
        return new LogRecord(new \DateTimeImmutable(), 'app', Level::Error, 'Failed', [], $extra);
    }
}
