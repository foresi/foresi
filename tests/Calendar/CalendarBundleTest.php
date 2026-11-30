<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Calendar;

use Foresi\Calendar\CalendarBundle;
use Foresi\Tests\Shared\Support\PrependsModuleBundles;
use PHPUnit\Framework\TestCase;

final class CalendarBundleTest extends TestCase
{
    use PrependsModuleBundles;

    public function testRegistersItsRateLimiters(): void
    {
        $builder = $this->builder('prod');
        new CalendarBundle()->prependExtension($this->configurator($builder, 'prod'), $builder);

        self::assertContains(['rate_limiter' => [
            'calendar_feed' => ['policy' => 'sliding_window', 'limit' => 30, 'interval' => '1 hour'],
        ]], $builder->getExtensionConfig('framework'));
    }

    public function testATestKeepsTheRateLimitersInMemory(): void
    {
        $builder = $this->builder('test');
        new CalendarBundle()->prependExtension($this->configurator($builder, 'test'), $builder);

        self::assertContains(['rate_limiter' => [
            'calendar_feed' => ['policy' => 'sliding_window', 'limit' => 30, 'interval' => '1 hour', 'storage_service' => 'test.calendar_feed_storage'],
        ]], $builder->getExtensionConfig('framework'));
    }
}
