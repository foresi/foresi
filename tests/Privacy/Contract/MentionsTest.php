<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Privacy\Contract;

use Foresi\Privacy\Contract\Mentions;
use Foresi\Shared\Contract\Privacy\DataSubject;
use PHPUnit\Framework\TestCase;

/**
 * Free text mentions a person by one of their names or e-mail addresses,
 * whatever the case.
 */
final class MentionsTest extends TestCase
{
    private const string PARTY = '0193a000-0000-7000-8000-000000000001';

    public function testTheTextMentionsANameOrAnAddressWhateverTheCase(): void
    {
        $subject = new DataSubject([self::PARTY], [], ['Jana@Example.com'], ['Jana Nováková', 'J. Nováková']);

        self::assertTrue(Mentions::matches($subject, 'Called JANA NOVÁKOVÁ about the invoice.'));
        self::assertTrue(Mentions::matches($subject, 'Wrote to jana@example.com.'));
        self::assertTrue(Mentions::matches($subject, 'Sent to j. nováková'));
        self::assertFalse(Mentions::matches($subject, 'Jana Novák called.'));
        self::assertFalse(Mentions::matches($subject, ''));
        self::assertFalse(Mentions::matches($subject, null));
    }

    public function testThePatternsAreLowercaseEscapedAndOncePerTerm(): void
    {
        $subject = new DataSubject([self::PARTY], [], ['jana_100%@example.com'], ['Jana Nováková', 'JANA NOVÁKOVÁ', 'Jana!']);

        self::assertSame(['%jana nováková%', '%jana!!%', '%jana!_100!%@example.com%'], Mentions::patterns($subject));
        self::assertSame('!', Mentions::ESCAPE);
    }

    public function testASubjectWithoutANameOrAnAddressIsMentionedNowhere(): void
    {
        $subject = new DataSubject([self::PARTY], []);

        self::assertSame([], Mentions::patterns($subject));
        self::assertFalse(Mentions::matches($subject, 'Anything at all.'));
    }
}
