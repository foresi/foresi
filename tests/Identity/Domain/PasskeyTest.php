<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Identity\Domain;

use Foresi\Identity\Domain\Passkey;
use Foresi\Identity\Domain\User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PasskeyTest extends TestCase
{
    public function testANewPasskeyKeepsWhatItWasGivenAndWasNeverUsed(): void
    {
        $passkey = $this->passkey(signCount: 3, synced: true);

        self::assertSame('user-1', $passkey->userId());
        self::assertSame('Laptop', $passkey->name());
        self::assertSame('Y3JlZGVudGlhbA', $passkey->credentialId());
        self::assertSame(3, $passkey->signCount());
        self::assertSame(['internal'], $passkey->transports());
        self::assertTrue($passkey->backupEligible());
        self::assertTrue($passkey->isSynced());
        self::assertNull($passkey->lastUsedAt());
        self::assertNull($passkey->signCountRegressedAt());
    }

    public function testTheNameIsTrimmed(): void
    {
        self::assertSame('Phone', $this->passkey('  Phone ')->name());
    }

    #[DataProvider('unusableNames')]
    public function testABlankOrLongNameIsRefused(string $name): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->passkey()->rename($name);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unusableNames(): iterable
    {
        yield 'blank' => ['   '];
        yield 'too long' => [str_repeat('ž', Passkey::NAME_MAX_LENGTH + 1)];
    }

    public function testANameOfTheLongestLengthIsKept(): void
    {
        $passkey = $this->passkey();
        $passkey->rename(str_repeat('ž', Passkey::NAME_MAX_LENGTH));

        self::assertSame(Passkey::NAME_MAX_LENGTH, mb_strlen($passkey->name()));
    }

    public function testAUseWithAGrowingCounterIsRecorded(): void
    {
        $passkey = $this->passkey(signCount: 3);
        $at = new \DateTimeImmutable('2026-12-14 10:00');
        $passkey->used(4, true, $at);

        self::assertSame(4, $passkey->signCount());
        self::assertTrue($passkey->isSynced());
        self::assertEquals($at, $passkey->lastUsedAt());
        self::assertNull($passkey->signCountRegressedAt());
    }

    public function testAnAuthenticatorWithoutACounterIsNoRegression(): void
    {
        $passkey = $this->passkey(signCount: 0);
        $passkey->used(0, false, new \DateTimeImmutable('2026-12-14 10:00'));

        self::assertNull($passkey->signCountRegressedAt());
    }

    #[DataProvider('regressions')]
    public function testACounterThatDidNotGrowIsMarkedAndTheHighestKept(int $stored, int $answered): void
    {
        $passkey = $this->passkey(signCount: $stored);
        $at = new \DateTimeImmutable('2026-12-14 10:00');
        $passkey->used($answered, false, $at);

        self::assertEquals($at, $passkey->signCountRegressedAt());
        self::assertSame(max($stored, $answered), $passkey->signCount());
        self::assertEquals($at, $passkey->lastUsedAt());
    }

    /**
     * @return iterable<string, array{int, int}>
     */
    public static function regressions(): iterable
    {
        yield 'the same' => [5, 5];
        yield 'lower' => [5, 2];
        yield 'back to zero' => [5, 0];
    }

    public function testACounterBeyondThePhpIntegerRangeOfADatabaseIsRead(): void
    {
        self::assertSame(4294967295, $this->passkey(signCount: 4294967295)->signCount());
    }

    public function testAPersonGetsOneUserHandleThatIsNotTheirId(): void
    {
        $user = new User('testing@example.com', 'hash', 'Example Person');
        $handle = $user->webauthnUserHandle();

        self::assertSame($handle, $user->webauthnUserHandle());
        self::assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43}$/', $handle);
        self::assertStringNotContainsString($user->id(), $handle);
        self::assertTrue($user->hasWebauthnUserHandle($handle));
        self::assertFalse($user->hasWebauthnUserHandle(strrev($handle)));
        self::assertFalse(new User('other@example.com', 'hash', 'Other')->hasWebauthnUserHandle($handle));
    }

    private function passkey(string $name = 'Laptop', int $signCount = 0, bool $synced = false): Passkey
    {
        return new Passkey('user-1', $name, 'Y3JlZGVudGlhbA', 'cHVibGlj', $signCount, ['internal'], '00000000-0000-0000-0000-000000000000', $synced, $synced, new \DateTimeImmutable('2026-12-01'));
    }
}
