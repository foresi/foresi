<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Shared\Infrastructure\Kernel;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * A setting added in a release has a default, so an installation whose environment
 * was written before that release still boots and serves requests.
 */
final class EnvironmentDefaultsTest extends KernelTestCase
{
    public function testTheBreachedPasswordCheckIsOnWhenTheEnvironmentDoesNotSetIt(): void
    {
        self::bootKernel();

        self::assertSame('true', self::getContainer()->getParameter('env(APP_PASSWORD_BREACH_CHECK)'));
    }
}
