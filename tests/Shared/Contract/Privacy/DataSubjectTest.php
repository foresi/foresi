<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Shared\Contract\Privacy;

use Foresi\Shared\Contract\Privacy\DataSubject;
use PHPUnit\Framework\TestCase;

final class DataSubjectTest extends TestCase
{
    public function testIsAContactOrAUserOrBoth(): void
    {
        self::assertSame(['p1'], new DataSubject(['p1'], [])->partyIds);
        self::assertSame(['u1'], new DataSubject([], ['u1'])->userIds);

        $this->expectException(\InvalidArgumentException::class);
        new DataSubject([], [], ['jana@example.com'], ['Jana Nováková']);
    }

    public function testKeepsEachValueOnceTrimmedAndTheAddressesInLowercase(): void
    {
        $subject = new DataSubject(['p1', ' p1 ', ''], ['u1', 'u1'], ['Jana@Example.com', 'jana@example.com ', ' '], ['Jana Nováková', ' Jana Nováková', 'Jana']);

        self::assertSame(['p1'], $subject->partyIds);
        self::assertSame(['u1'], $subject->userIds);
        self::assertSame(['jana@example.com'], $subject->emailAddresses);
        self::assertSame(['Jana Nováková', 'Jana'], $subject->names);
    }

    public function testKnowsItsAddressesWhateverTheirCase(): void
    {
        $subject = new DataSubject(['p1'], [], ['ŽOFIE@example.com']);

        self::assertSame(['žofie@example.com'], $subject->emailAddresses);
        self::assertTrue($subject->hasEmailAddress(' Žofie@EXAMPLE.com'));
        self::assertFalse($subject->hasEmailAddress('jana@example.com'));
    }
}
