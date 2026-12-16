<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Identity\Domain;

use Foresi\Identity\Domain\User;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

final class UserPasswordTest extends TestCase
{
    public function testANewPasswordReplacesTheHashAndForgetsTheTrustedBrowsers(): void
    {
        $user = new User('testing@example.com', 'old-hash', 'Example Person');
        $user->enrolTwoFactor('sealed', ['code-hash']);

        $user->changePassword('new-hash');

        self::assertSame('new-hash', (string) $user->passwordHash());
        self::assertSame(1, $user->trustedDeviceVersion());
        // Unlike a reset, the two-factor sign-in itself stays.
        self::assertTrue($user->hasTwoFactor());
        self::assertTrue($user->hasRecoveryCode('code-hash'));
    }

    public function testAnEmptyHashIsRefused(): void
    {
        $user = new User('testing@example.com', 'old-hash', 'Example Person');

        try {
            $user->changePassword('');
            self::fail('An empty hash was accepted.');
        } catch (\InvalidArgumentException) {
            self::assertSame('old-hash', (string) $user->passwordHash());
            self::assertSame(0, $user->trustedDeviceVersion());
        }
    }

    public function testForgettingTheTrustedBrowsersKeepsEverythingElse(): void
    {
        $user = new User('testing@example.com', 'hash', 'Example Person');
        $user->enrolTwoFactor('sealed', ['code-hash']);

        $user->forgetTrustedDevices();
        $user->forgetTrustedDevices();

        self::assertSame(2, $user->trustedDeviceVersion());
        self::assertSame('sealed', $user->totpSecretSealed());
        self::assertSame('hash', (string) $user->passwordHash());
    }

    public function testAPasswordIsDueForTheBreachCheckUntilCheckedAndAgainAfterThirtyDays(): void
    {
        $now = new MockClock('2026-12-13 10:00:00')->now();
        $user = new User('testing@example.com', 'hash', 'Example Person');
        self::assertNull($user->passwordCheckedAt());
        self::assertTrue($user->passwordCheckDue($now));

        $user->markPasswordChecked($now);

        self::assertSame($now, $user->passwordCheckedAt());
        self::assertFalse($user->passwordCheckDue($now));
        self::assertFalse($user->passwordCheckDue($now->modify('+30 days -1 second')));
        self::assertTrue($user->passwordCheckDue($now->modify('+30 days')));
    }

    public function testANewPasswordIsDueForTheBreachCheckAtTheNextSignIn(): void
    {
        $now = new MockClock('2026-12-13 10:00:00')->now();
        $user = new User('testing@example.com', 'hash', 'Example Person');
        $user->markPasswordChecked($now);

        $user->changePassword('new-hash');

        self::assertNull($user->passwordCheckedAt());
        self::assertTrue($user->passwordCheckDue($now));
    }
}
