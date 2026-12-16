<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Identity\Application;

use Foresi\Identity\Application\BreachCheck;
use Foresi\Identity\Application\CompromisedPasswords;
use Foresi\Identity\Application\MembershipDirectory;
use Foresi\Identity\Application\Organisation;
use Foresi\Identity\Application\PasswordChangedNotice;
use Foresi\Identity\Application\PasswordHashing;
use Foresi\Identity\Application\PasswordPolicy;
use Foresi\Identity\Application\PasswordRefused;
use Foresi\Identity\Application\PasswordResetMail;
use Foresi\Identity\Application\PasswordResetRefused;
use Foresi\Identity\Application\ResetPassword;
use Foresi\Identity\Domain\PasswordResetToken;
use Foresi\Identity\Domain\Role;
use Foresi\Identity\Domain\User;
use Foresi\Shared\Contract\RefusalKind;
use Foresi\Tests\Identity\Support\InMemoryUsers;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

final class ResetPasswordTest extends TestCase
{
    private const string NEW_PASSWORD = 'a-new-and-long-password';

    private MockClock $clock;
    private User $member;
    private User $former;
    private InMemoryUsers $users;
    private ResetMails $mail;
    /** @var list<array{User, \DateTimeImmutable}> */
    private array $notices = [];

    protected function setUp(): void
    {
        $this->clock = new MockClock('2026-12-17 10:00:00');
        $this->member = new User('testing@example.com', 'hashed:old-password', 'Example Person');
        $this->former = new User('former@example.com', 'hashed:old-password', 'Former Person');
        $this->users = new InMemoryUsers($this->member, $this->former);
        $this->mail = new ResetMails();
    }

    public function testAMemberGetsALinkThatWorksForAnHour(): void
    {
        $this->service()->request(' Testing@Example.com ');

        self::assertSame(1, $this->users->saves);
        self::assertCount(1, $this->mail->sent);
        [$user, $token, $expiresAt] = $this->mail->sent[0];
        self::assertSame($this->member, $user);
        self::assertTrue(PasswordResetToken::isWellFormed($token));
        self::assertSame('2026-12-17 11:00:00', $expiresAt->format('Y-m-d H:i:s'));
        self::assertSame($this->member, $this->service()->open($token));
        $this->clock->modify('+60 minutes');
        self::assertNull($this->service()->open($token));
    }

    public function testAnAddressWithoutAnActiveMemberGetsNothing(): void
    {
        $this->service()->request('nobody@example.com');
        $this->service()->request('former@example.com');

        self::assertSame(0, $this->users->saves);
        self::assertSame([], $this->mail->sent);
    }

    public function testWithoutThePageOrMailNoLinkGoesOut(): void
    {
        $this->mail->page = false;
        self::assertFalse($this->service()->available());
        $this->assertRefused(PasswordResetRefused::NO_RESET_PAGE, RefusalKind::Conflict, fn () => $this->service()->request('testing@example.com'));

        $this->mail->page = true;
        $this->mail->configured = false;
        self::assertFalse($this->service()->available());
        $this->assertRefused(PasswordResetRefused::MAIL_UNAVAILABLE, RefusalKind::Conflict, fn () => $this->service()->request('testing@example.com'));

        $this->mail->configured = true;
        self::assertTrue($this->service()->available());
        self::assertSame([], $this->mail->sent);
    }

    public function testTheLinkSetsThePasswordOnceEndsSessionsAndSendsTheNotice(): void
    {
        $this->service()->request('testing@example.com');
        $token = $this->mail->sent[0][1];

        $user = $this->service()->reset($token, self::NEW_PASSWORD);

        self::assertSame($this->member, $user);
        self::assertSame('hashed:'.self::NEW_PASSWORD, $this->member->passwordHash());
        self::assertSame(1, $this->member->sessionVersion());
        self::assertSame(2, $this->users->saves);
        self::assertCount(1, $this->notices);
        self::assertSame($this->member, $this->notices[0][0]);
        self::assertEquals($this->clock->now(), $this->notices[0][1]);
        $this->assertRefused(PasswordResetRefused::LINK_UNKNOWN, RefusalKind::NotFound, fn () => $this->service()->reset($token, self::NEW_PASSWORD));
    }

    public function testANewPasswordFollowsThePolicyAndARefusalKeepsTheLink(): void
    {
        $this->service()->request('testing@example.com');
        $token = $this->mail->sent[0][1];

        foreach (['short' => PasswordRefused::TOO_SHORT, 'a-breached-long-password' => PasswordRefused::COMPROMISED] as $password => $reason) {
            try {
                $this->service()->reset($token, $password);
                self::fail('The password was set.');
            } catch (PasswordRefused $refused) {
                self::assertSame($reason, $refused->reason());
            }
        }

        self::assertSame('hashed:old-password', $this->member->passwordHash());
        self::assertSame([], $this->notices);
        self::assertSame($this->member, $this->service()->open($token));
    }

    public function testAMalformedUnknownOrReplacedLinkOpensNothing(): void
    {
        $this->service()->request('testing@example.com');
        $first = $this->mail->sent[0][1];
        $this->service()->request('testing@example.com');

        self::assertNull($this->service()->open('not-a-token'));
        self::assertNull($this->service()->open(PasswordResetToken::generate()));
        self::assertNull($this->service()->open($first));
        self::assertSame($this->member, $this->service()->open($this->mail->sent[1][1]));
        $this->assertRefused(PasswordResetRefused::LINK_UNKNOWN, RefusalKind::NotFound, fn () => $this->service()->reset($first, self::NEW_PASSWORD));
    }

    public function testARefusalSaysWhyInWords(): void
    {
        foreach (PasswordResetRefused::REASONS as $reason) {
            $refused = new PasswordResetRefused($reason);
            self::assertNotSame('', $refused->getMessage());
            self::assertNull($refused->field());
            self::assertSame([], $refused->details());
        }
        self::assertStringContainsString('without its screens', new PasswordResetRefused(PasswordResetRefused::NO_RESET_PAGE)->getMessage());
        $this->expectException(\InvalidArgumentException::class);
        new PasswordResetRefused('other');
    }

    /**
     * @param callable(): mixed $call
     */
    private function assertRefused(string $reason, RefusalKind $kind, callable $call): void
    {
        try {
            $call();
            self::fail('Nothing was refused.');
        } catch (PasswordResetRefused $refused) {
            self::assertSame($reason, $refused->reason());
            self::assertSame($kind, $refused->kind());
        }
    }

    private function service(): ResetPassword
    {
        $memberships = new readonly class($this->member) implements MembershipDirectory {
            public function __construct(private User $member)
            {
            }

            public function roleOf(string $userId): ?Role
            {
                return $userId === $this->member->id() ? Role::Member : null;
            }

            public function organisationOf(string $userId): ?Organisation
            {
                return null;
            }
        };
        $hashing = new class implements PasswordHashing {
            public function hash(string $password): string
            {
                return 'hashed:'.$password;
            }

            public function verify(string $hash, string $password): bool
            {
                return 'hashed:'.$password === $hash;
            }
        };
        $compromised = new class implements CompromisedPasswords {
            public function check(string $password): BreachCheck
            {
                return 'a-breached-long-password' === $password ? BreachCheck::Breached : BreachCheck::Clear;
            }
        };
        $notice = new readonly class($this) implements PasswordChangedNotice {
            public function __construct(private ResetPasswordTest $test)
            {
            }

            public function send(User $user, \DateTimeImmutable $changedAt): void
            {
                $this->test->noticed($user, $changedAt);
            }
        };

        return new ResetPassword($this->users, $memberships, $hashing, new PasswordPolicy($compromised, true), $this->mail, $notice, $this->clock);
    }

    /** @internal for the fake above */
    public function noticed(User $user, \DateTimeImmutable $at): void
    {
        $this->notices[] = [$user, $at];
    }
}

final class ResetMails implements PasswordResetMail
{
    public bool $configured = true;
    public bool $page = true;
    /** @var list<array{User, string, \DateTimeImmutable}> */
    public array $sent = [];

    public function isConfigured(): bool
    {
        return $this->configured;
    }

    public function available(): bool
    {
        return $this->page;
    }

    public function send(User $user, string $token, \DateTimeImmutable $expiresAt): void
    {
        $this->sent[] = [$user, $token, $expiresAt];
    }
}
