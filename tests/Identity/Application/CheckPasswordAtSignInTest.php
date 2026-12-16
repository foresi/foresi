<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Identity\Application;

use Foresi\Identity\Application\BreachCheck;
use Foresi\Identity\Application\CheckPasswordAtSignIn;
use Foresi\Identity\Application\CompromisedPasswords;
use Foresi\Identity\Application\UserRepository;
use Foresi\Identity\Domain\User;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

final class CheckPasswordAtSignInTest extends TestCase
{
    private MockClock $clock;
    private User $user;
    private BreachCheck $answer = BreachCheck::Clear;
    /** @var list<string> */
    private array $asked = [];
    private int $saved = 0;

    protected function setUp(): void
    {
        $this->clock = new MockClock('2026-12-13 10:00:00');
        $this->user = new User('testing@example.com', 'hash', 'Example Person');
    }

    public function testAClearPasswordIsMarkedCheckedAndNotAskedAgainForThirtyDays(): void
    {
        self::assertFalse($this->check());

        self::assertSame(['the-typed-password'], $this->asked());
        self::assertEquals($this->clock->now(), $this->user->passwordCheckedAt());
        self::assertSame(1, $this->saved);

        $this->clock->modify('+30 days -1 second');
        self::assertFalse($this->check());
        self::assertCount(1, $this->asked());
        self::assertSame(1, $this->saved);

        $this->clock->modify('+1 second');
        self::assertFalse($this->check());
        self::assertCount(2, $this->asked());
        self::assertSame(2, $this->saved);
    }

    public function testABreachedPasswordMustChangeAndIsAskedAgainAtEverySignIn(): void
    {
        $this->answer = BreachCheck::Breached;

        self::assertTrue($this->check());
        self::assertTrue($this->check());

        self::assertCount(2, $this->asked());
        self::assertNull($this->user->passwordCheckedAt());
        self::assertSame(0, $this->saved);
    }

    public function testAnUnreachableListLetsThePersonInAndIsTriedAgainAtTheNextSignIn(): void
    {
        $this->answer = BreachCheck::Unavailable;

        self::assertFalse($this->check());
        self::assertFalse($this->check());

        self::assertCount(2, $this->asked());
        self::assertNull($this->user->passwordCheckedAt());
        self::assertSame(0, $this->saved);
    }

    public function testAnUnknownPersonIsNotChecked(): void
    {
        self::assertFalse($this->service()->mustChange('no-such-id', 'the-typed-password'));

        self::assertSame([], $this->asked());
    }

    private function check(): bool
    {
        return $this->service()->mustChange($this->user->id(), 'the-typed-password');
    }

    private function service(): CheckPasswordAtSignIn
    {
        $test = $this;
        $users = new readonly class($test) implements UserRepository {
            public function __construct(private CheckPasswordAtSignInTest $test)
            {
            }

            public function findByEmail(string $email): ?User
            {
                return null;
            }

            public function findByPendingEmailToken(string $tokenHash): ?User
            {
                return null;
            }

            public function findByPasswordResetToken(string $tokenHash): ?User
            {
                return null;
            }

            public function findById(string $id): ?User
            {
                return $this->test->user($id);
            }

            public function namesOf(array $ids): array
            {
                return [];
            }

            public function save(User $user): void
            {
                $this->test->saved();
            }
        };
        $compromised = new readonly class($test) implements CompromisedPasswords {
            public function __construct(private CheckPasswordAtSignInTest $test)
            {
            }

            public function check(string $password): BreachCheck
            {
                return $this->test->answer($password);
            }
        };

        return new CheckPasswordAtSignIn($users, $compromised, $this->clock);
    }

    /**
     * The passwords looked up so far; read through a method, since the fake adds to them.
     *
     * @return list<string>
     */
    private function asked(): array
    {
        return $this->asked;
    }

    /** @internal for the fakes above */
    public function user(string $id): ?User
    {
        return $id === $this->user->id() ? $this->user : null;
    }

    /** @internal for the fakes above */
    public function saved(): void
    {
        ++$this->saved;
    }

    /** @internal for the fakes above */
    public function answer(string $password): BreachCheck
    {
        $this->asked[] = $password;

        return $this->answer;
    }
}
