<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Identity\Application;

use Foresi\Identity\Application\Provider\InvitationLink;
use Foresi\Identity\Application\Provider\ProviderIdentity;
use PHPUnit\Framework\TestCase;

/**
 * The account at a provider kept for an invitation while the person chooses a
 * password: for that invitation only, for ten minutes, and as an array in the
 * session.
 */
final class InvitationLinkTest extends TestCase
{
    public function testTheSessionKeepsItAsAnArray(): void
    {
        $link = new InvitationLink('token-1', 'provider-1', 'Google', new ProviderIdentity('https://accounts.google.com', 'subject-1', 'tenant-1', 'person@example.com', 'Example Person', ['pwd', 'mfa']), new \DateTimeImmutable('2026-12-16 09:00:00+00:00'));

        $back = InvitationLink::fromArray($link->toArray());

        self::assertEquals($link, $back);
        self::assertSame('2026-12-16T09:00:00+00:00', $link->toArray()['verified']);
        self::assertSame(['pwd', 'mfa'], $link->toArray()['methods']);
        $bare = new InvitationLink('token-1', 'provider-1', 'Google', new ProviderIdentity('https://accounts.google.com', 'subject-1', null, null), new \DateTimeImmutable('2026-12-16 09:00:00+00:00'));
        self::assertEquals($bare, InvitationLink::fromArray($bare->toArray()));
    }

    public function testItIsForItsInvitationForTenMinutes(): void
    {
        $link = InvitationLink::fromArray($this->stored([]));
        self::assertNotNull($link);

        self::assertTrue($link->isFor('token-1', new \DateTimeImmutable('2026-12-16 09:10:00+00:00')));
        self::assertFalse($link->hasExpired(new \DateTimeImmutable('2026-12-16 09:10:00+00:00')));
        self::assertTrue($link->hasExpired(new \DateTimeImmutable('2026-12-16 09:10:01+00:00')));
        self::assertFalse($link->isFor('token-1', new \DateTimeImmutable('2026-12-16 09:10:01+00:00')));
        self::assertFalse($link->isFor('token-2', new \DateTimeImmutable('2026-12-16 09:00:00+00:00')));
    }

    public function testWhatIsNotALinkIsNone(): void
    {
        self::assertNull(InvitationLink::fromArray(null));
        self::assertNull(InvitationLink::fromArray('link'));
        foreach (['invitation', 'provider', 'provider_name', 'issuer', 'subject', 'verified'] as $key) {
            self::assertNull(InvitationLink::fromArray($this->stored([$key => ''])), $key);
            self::assertNull(InvitationLink::fromArray($this->stored([$key => 1])), $key);
        }
        foreach (['tenant', 'email', 'name'] as $key) {
            self::assertNull(InvitationLink::fromArray($this->stored([$key => 1])), $key);
            self::assertNotNull(InvitationLink::fromArray($this->stored([$key => null])), $key);
        }
        self::assertNull(InvitationLink::fromArray($this->stored(['methods' => 'mfa'])));
        self::assertNull(InvitationLink::fromArray($this->stored(['methods' => ['mfa', 1]])));
        self::assertNull(InvitationLink::fromArray($this->stored(['methods' => ['a' => 'mfa']])));
        self::assertNull(InvitationLink::fromArray($this->stored(['verified' => 'yesterday'])));
        self::assertNotNull(InvitationLink::fromArray($this->stored(['methods' => []])));
    }

    /**
     * @param array<string, mixed> $changes
     *
     * @return array<string, mixed>
     */
    private function stored(array $changes): array
    {
        return $changes + ['invitation' => 'token-1', 'provider' => 'provider-1', 'provider_name' => 'Google', 'issuer' => 'https://accounts.google.com', 'subject' => 'subject-1',
            'tenant' => null, 'email' => 'person@example.com', 'name' => 'Example Person', 'methods' => ['pwd'], 'verified' => '2026-12-16T09:00:00+00:00'];
    }
}
