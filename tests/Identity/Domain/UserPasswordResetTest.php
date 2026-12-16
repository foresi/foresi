<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Identity\Domain;

use Foresi\Identity\Domain\PasswordResetToken;
use Foresi\Identity\Domain\User;
use PHPUnit\Framework\TestCase;

final class UserPasswordResetTest extends TestCase
{
    private const string HASH = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    public function testALinkWorksUntilItExpires(): void
    {
        $user = $this->user();
        $expires = new \DateTimeImmutable('2026-12-17 11:00:00');

        self::assertFalse($user->passwordResetOpen(new \DateTimeImmutable('2026-12-17 10:00:00')));
        $user->requestPasswordReset(self::HASH, $expires);

        self::assertTrue($user->passwordResetOpen(new \DateTimeImmutable('2026-12-17 10:59:59')));
        self::assertFalse($user->passwordResetOpen($expires));
    }

    public function testARequestNeedsTheHashOfItsLink(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->user()->requestPasswordReset('', new \DateTimeImmutable('2026-12-17 11:00:00'));
    }

    public function testCancelForgetsTheLink(): void
    {
        $user = $this->user();
        $user->requestPasswordReset(self::HASH, new \DateTimeImmutable('2026-12-17 11:00:00'));

        $user->cancelPasswordReset();

        self::assertFalse($user->passwordResetOpen(new \DateTimeImmutable('2026-12-17 10:00:00')));
    }

    public function testAResetSetsThePasswordOnceEndsEverySessionAndKeepsTheSecondFactor(): void
    {
        $user = $this->user();
        $user->enrolTwoFactor('sealed', ['code']);
        $user->markPasswordChecked(new \DateTimeImmutable('2026-12-01'));
        $now = new \DateTimeImmutable('2026-12-17 10:30:00');
        $user->requestPasswordReset(self::HASH, new \DateTimeImmutable('2026-12-17 11:00:00'));
        $sessions = $user->sessionVersion();
        $devices = $user->trustedDeviceVersion();

        $user->resetPassword('new-hash', $now);

        self::assertSame('new-hash', (string) $user->passwordHash());
        self::assertSame($sessions + 1, $user->sessionVersion());
        self::assertSame($devices + 1, $user->trustedDeviceVersion());
        self::assertNull($user->passwordCheckedAt());
        self::assertFalse($user->passwordResetOpen($now));
        self::assertTrue($user->hasTwoFactor());
        $this->expectException(\LogicException::class);
        $user->resetPassword('another-hash', $now);
    }

    public function testAnExpiredLinkSetsNothing(): void
    {
        $user = $this->user();
        $user->requestPasswordReset(self::HASH, new \DateTimeImmutable('2026-12-17 11:00:00'));

        try {
            $user->resetPassword('new-hash', new \DateTimeImmutable('2026-12-17 11:00:00'));
            self::fail('The expired link set a password.');
        } catch (\LogicException) {
        }

        self::assertSame('hash', (string) $user->passwordHash());
        self::assertSame(0, $user->sessionVersion());
    }

    public function testAChangedPasswordOrAddressVoidsTheLink(): void
    {
        $now = new \DateTimeImmutable('2026-12-17 10:00:00');
        $changed = $this->user();
        $changed->requestPasswordReset(self::HASH, $now->modify('+1 hour'));
        $changed->changePassword('other-hash');
        self::assertFalse($changed->passwordResetOpen($now));

        $moved = $this->user();
        $moved->requestPasswordReset(self::HASH, $now->modify('+1 hour'));
        $moved->requestEmailChange('new@example.com', self::HASH, $now->modify('+1 day'));
        self::assertTrue($moved->passwordResetOpen($now));
        $moved->confirmEmailChange($now);
        self::assertFalse($moved->passwordResetOpen($now));
    }

    public function testATokenIs32RandomBytesKeptAsItsSha256(): void
    {
        $token = PasswordResetToken::generate();

        self::assertTrue(PasswordResetToken::isWellFormed($token));
        self::assertSame(43, \strlen($token));
        self::assertNotSame($token, PasswordResetToken::generate());
        self::assertSame(hash('sha256', $token), PasswordResetToken::hash($token));
        self::assertFalse(PasswordResetToken::isWellFormed($token.'a'));
        self::assertFalse(PasswordResetToken::isWellFormed('x'.$token));
        self::assertFalse(PasswordResetToken::isWellFormed(substr($token, 1).'+'));
    }

    private function user(): User
    {
        return new User('testing@example.com', 'hash', 'Example Person');
    }
}
