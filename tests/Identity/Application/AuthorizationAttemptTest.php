<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Identity\Application;

use Foresi\Identity\Application\Provider\AttemptPurpose;
use Foresi\Identity\Application\Provider\AuthorizationAttempt;
use PHPUnit\Framework\TestCase;

/**
 * One trip to a provider: fresh random values each time, kept in the session
 * as an array, good for ten minutes and for its own state only.
 */
final class AuthorizationAttemptTest extends TestCase
{
    public function testAnAttemptHasItsOwnRandomValues(): void
    {
        $now = new \DateTimeImmutable('2026-12-15 09:00:00');
        $one = AuthorizationAttempt::start('provider-1', AttemptPurpose::SignIn, null, $now);
        $two = AuthorizationAttempt::start('provider-1', AttemptPurpose::SignIn, null, $now);

        foreach ([$one->state, $one->nonce, $one->codeVerifier] as $value) {
            self::assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43}$/', $value);
        }
        self::assertNotSame($one->state, $one->nonce);
        self::assertNotSame($one->state, $two->state);
        self::assertNotSame($one->codeVerifier, $two->codeVerifier);
    }

    public function testTheChallengeIsTheS256OfTheVerifier(): void
    {
        // RFC 7636, appendix B.
        $attempt = AuthorizationAttempt::fromArray($this->stored(['verifier' => 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk']));

        self::assertSame('E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM', $attempt?->codeChallenge());
    }

    public function testTheSessionKeepsItAsAnArray(): void
    {
        $attempt = AuthorizationAttempt::start('provider-1', AttemptPurpose::Link, 'user-1', new \DateTimeImmutable('2026-12-15 09:00:00+00:00'));

        $back = AuthorizationAttempt::fromArray($attempt->toArray());

        self::assertEquals($attempt, $back);
        self::assertSame('link', $attempt->toArray()['purpose']);
        self::assertSame('2026-12-15T09:00:00+00:00', $attempt->toArray()['started']);
    }

    public function testAnInvitationAttemptKeepsItsToken(): void
    {
        $attempt = AuthorizationAttempt::start('provider-1', AttemptPurpose::Invitation, null, new \DateTimeImmutable('2026-12-15 09:00:00+00:00'), 'token-1');

        $back = AuthorizationAttempt::fromArray($attempt->toArray());

        self::assertEquals($attempt, $back);
        self::assertSame('token-1', $back?->invitationToken);
        self::assertSame('invitation', $attempt->toArray()['purpose']);
        self::assertNull(AuthorizationAttempt::start('provider-1', AttemptPurpose::SignIn, null, new \DateTimeImmutable())->toArray()['invitation']);
    }

    public function testWhatIsNotAnAttemptIsNone(): void
    {
        self::assertNull(AuthorizationAttempt::fromArray(null));
        self::assertNull(AuthorizationAttempt::fromArray('attempt'));
        foreach (['provider', 'state', 'nonce', 'verifier', 'started'] as $key) {
            self::assertNull(AuthorizationAttempt::fromArray($this->stored([$key => ''])), $key);
            self::assertNull(AuthorizationAttempt::fromArray($this->stored([$key => 1])), $key);
        }
        self::assertNull(AuthorizationAttempt::fromArray($this->stored(['purpose' => 'other'])));
        self::assertNull(AuthorizationAttempt::fromArray($this->stored(['purpose' => 1])));
        self::assertNull(AuthorizationAttempt::fromArray($this->stored(['started' => 'yesterday'])));
        self::assertNull(AuthorizationAttempt::fromArray($this->stored(['user' => 'user-1'])));
        self::assertNull(AuthorizationAttempt::fromArray($this->stored(['purpose' => 'link'])));
        self::assertNull(AuthorizationAttempt::fromArray($this->stored(['purpose' => 'link', 'user' => 7])));
        self::assertNotNull(AuthorizationAttempt::fromArray($this->stored(['purpose' => 'link', 'user' => 'user-1'])));
        self::assertNull(AuthorizationAttempt::fromArray($this->stored(['invitation' => 'token-1'])));
        self::assertNull(AuthorizationAttempt::fromArray($this->stored(['purpose' => 'invitation'])));
        self::assertNull(AuthorizationAttempt::fromArray($this->stored(['purpose' => 'invitation', 'invitation' => ''])));
        self::assertNull(AuthorizationAttempt::fromArray($this->stored(['purpose' => 'invitation', 'invitation' => 7])));
        self::assertNull(AuthorizationAttempt::fromArray($this->stored(['purpose' => 'invitation', 'invitation' => 'token-1', 'user' => 'user-1'])));
        self::assertNotNull(AuthorizationAttempt::fromArray($this->stored(['purpose' => 'invitation', 'invitation' => 'token-1'])));
    }

    #[\PHPUnit\Framework\Attributes\DoesNotPerformAssertions]
    public function testOnlyALinkNamesThePersonAndOnlyAnInvitationItsToken(): void
    {
        $now = new \DateTimeImmutable();
        foreach ([[AttemptPurpose::SignIn, 'user-1', null], [AttemptPurpose::Link, null, null], [AttemptPurpose::SignIn, null, 'token-1'], [AttemptPurpose::Invitation, null, null], [AttemptPurpose::Invitation, null, ''], [AttemptPurpose::Link, 'user-1', 'token-1']] as [$purpose, $user, $token]) {
            try {
                AuthorizationAttempt::start('provider-1', $purpose, $user, $now, $token);
                self::fail('The attempt was made.');
            } catch (\InvalidArgumentException) {
            }
        }
    }

    public function testAnAttemptLastsTenMinutesAndAnswersItsOwnState(): void
    {
        $attempt = AuthorizationAttempt::fromArray($this->stored([]));
        self::assertNotNull($attempt);

        self::assertFalse($attempt->hasExpired(new \DateTimeImmutable('2026-12-15 09:10:00+00:00')));
        self::assertTrue($attempt->hasExpired(new \DateTimeImmutable('2026-12-15 09:10:01+00:00')));
        self::assertTrue($attempt->answers('state-1'));
        self::assertFalse($attempt->answers('state-2'));
        self::assertFalse($attempt->answers(''));
    }

    /**
     * @param array<string, mixed> $changes
     *
     * @return array<string, mixed>
     */
    private function stored(array $changes): array
    {
        return $changes + ['provider' => 'provider-1', 'purpose' => 'sign_in', 'user' => null, 'state' => 'state-1', 'nonce' => 'nonce-1', 'verifier' => 'verifier-1', 'started' => '2026-12-15T09:00:00+00:00'];
    }
}
