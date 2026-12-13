<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Identity\Application;

use Foresi\Identity\Application\BreachCheck;
use Foresi\Identity\Application\CompromisedPasswords;
use Foresi\Identity\Application\PasswordPolicy;
use Foresi\Identity\Application\PasswordRefused;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PasswordPolicyTest extends TestCase
{
    public function testTheMinimumIsTwelveWhenTwoFactorSignInIsRequiredAndFifteenWhenNot(): void
    {
        self::assertSame(12, $this->policy(twoFactorRequired: true)->minLength());
        self::assertSame(15, $this->policy(twoFactorRequired: false)->minLength());
    }

    /**
     * @return iterable<string, array{bool, string, string}>
     */
    public static function refused(): iterable
    {
        yield 'shorter than 12 with two-factor sign-in' => [true, str_repeat('a', 11), PasswordRefused::TOO_SHORT];
        yield 'shorter than 15 without it' => [false, str_repeat('a', 14), PasswordRefused::TOO_SHORT];
        yield 'counted in characters, not bytes' => [true, str_repeat('é', 11), PasswordRefused::TOO_SHORT];
        yield 'longer than the hasher takes' => [true, str_repeat('a', PasswordPolicy::MAX_LENGTH + 1), PasswordRefused::TOO_LONG];
        yield 'known from a breach' => [true, 'password1234', PasswordRefused::COMPROMISED];
    }

    #[DataProvider('refused')]
    public function testRefuses(bool $twoFactorRequired, string $password, string $reason): void
    {
        try {
            $this->policy($twoFactorRequired)->check($password);
            self::fail('The password was accepted.');
        } catch (PasswordRefused $refused) {
            self::assertSame($reason, $refused->reason());
            self::assertSame(PasswordRefused::NEW_FIELD, $refused->field());
        }
    }

    public function testAcceptsAPassphraseWithoutSymbolsOrNumbers(): void
    {
        $this->expectNotToPerformAssertions();

        $this->policy(true)->check(str_repeat('é', 12));
        $this->policy(false)->check('correct horse battery');
        $this->policy(true)->check(str_repeat('a', PasswordPolicy::MAX_LENGTH));
        // Fail open: an outage of the list keeps nobody from setting a password.
        $this->policy(true)->check('the list is down today');
    }

    private function policy(bool $twoFactorRequired): PasswordPolicy
    {
        return new PasswordPolicy(new class implements CompromisedPasswords {
            public function check(#[\SensitiveParameter] string $password): BreachCheck
            {
                return match ($password) {
                    'password1234' => BreachCheck::Breached,
                    'the list is down today' => BreachCheck::Unavailable,
                    default => BreachCheck::Clear,
                };
            }
        }, $twoFactorRequired);
    }
}
