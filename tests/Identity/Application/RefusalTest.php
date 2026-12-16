<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Identity\Application;

use Foresi\Identity\Application\InvitationRefused;
use Foresi\Identity\Application\PeopleRefused;
use Foresi\Shared\Contract\RefusalKind;
use PHPUnit\Framework\TestCase;

final class RefusalTest extends TestCase
{
    public function testAnInvitationRefusalSaysWhy(): void
    {
        $refusal = new InvitationRefused('not_pending');

        self::assertSame('not_pending', $refusal->reason);
        self::assertSame('not_pending', $refusal->reason());
        self::assertSame(RefusalKind::Conflict, $refusal->kind());
        self::assertNull($refusal->field());
        self::assertSame('This invitation was accepted or revoked already: invite the person again.', $refusal->getMessage());
    }

    public function testAnInvitationRefusalNamesItsKindAndField(): void
    {
        $kinds = [];
        $fields = [];
        foreach (InvitationRefused::REASONS as $reason) {
            $refusal = new InvitationRefused($reason);
            $kinds[$reason] = $refusal->kind();
            $fields[$reason] = $refusal->field();
            self::assertSame([], $refusal->details());
            self::assertSame('unknown' === $reason ? 'not_found' : $reason, $refusal->reason(), 'an unknown invitation is not_found over the API');
        }

        self::assertSame([
            'email' => RefusalKind::Invalid, 'name' => RefusalKind::Invalid, 'role' => RefusalKind::Invalid, 'contact' => RefusalKind::Invalid,
            'member' => RefusalKind::Conflict, 'unknown' => RefusalKind::NotFound, 'not_pending' => RefusalKind::Conflict,
            'user_exists' => RefusalKind::Conflict, 'other_user' => RefusalKind::Forbidden, 'owner_only' => RefusalKind::Forbidden,
            'no_accept_page' => RefusalKind::Conflict,
        ], $kinds);
        self::assertSame([
            'email' => 'email', 'name' => 'name', 'role' => 'role', 'contact' => 'contactId', 'member' => 'email',
            'unknown' => null, 'not_pending' => null, 'user_exists' => null, 'other_user' => null, 'owner_only' => null, 'no_accept_page' => null,
        ], $fields);
    }

    public function testAChangeRefusalSaysWhy(): void
    {
        $refusal = new PeopleRefused('last_owner');

        self::assertSame('last_owner', $refusal->reason);
        self::assertSame('The change is refused: last_owner.', $refusal->getMessage());
    }

    public function testOnlyKnownReasonsAreGiven(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new PeopleRefused('whatever');
    }
}
