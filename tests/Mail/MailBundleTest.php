<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Mail;

use Foresi\Mail\MailBundle;
use Foresi\Tests\Shared\Support\PrependsModuleBundles;
use PHPUnit\Framework\TestCase;

final class MailBundleTest extends TestCase
{
    use PrependsModuleBundles;

    public function testRegistersItsRateLimiters(): void
    {
        $builder = $this->builder('prod');
        new MailBundle()->prependExtension($this->configurator($builder, 'prod'), $builder);

        self::assertContains(['rate_limiter' => [
            'inbound_mail' => ['policy' => 'sliding_window', 'limit' => 120, 'interval' => '1 minute'],
            'inbound_mail_relay' => ['policy' => 'sliding_window', 'limit' => 600, 'interval' => '1 minute'],
        ]], $builder->getExtensionConfig('framework'));
    }

    public function testATestKeepsTheRateLimitersInMemory(): void
    {
        $builder = $this->builder('test');
        new MailBundle()->prependExtension($this->configurator($builder, 'test'), $builder);

        self::assertContains(['rate_limiter' => [
            'inbound_mail' => ['policy' => 'sliding_window', 'limit' => 120, 'interval' => '1 minute', 'storage_service' => 'test.inbound_mail_storage'],
            'inbound_mail_relay' => ['policy' => 'sliding_window', 'limit' => 600, 'interval' => '1 minute', 'storage_service' => 'test.inbound_mail_relay_storage'],
        ]], $builder->getExtensionConfig('framework'));
    }
}
