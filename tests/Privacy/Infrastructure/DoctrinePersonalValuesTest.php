<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Privacy\Infrastructure;

use Foresi\Privacy\Contract\PersonalValues;
use Foresi\Shared\Contract\Privacy\DataSubject;
use Foresi\Tests\Privacy\Fixtures\FixtureLetter;
use Foresi\Tests\Privacy\Support\PrivacyTestCase;

final class DoctrinePersonalValuesTest extends PrivacyTestCase
{
    public function testEraseReplacesIdentifyingValuesAndMentionsAndGivesTheFiles(): void
    {
        $letter = $this->letter('Dear Jana Example, write to JANA@example.com. Jana.', $this->jana->id(), null, 'copies/letter.pdf');

        $files = $this->personal()->erase($letter, $this->subject());
        $this->em->flush();
        $this->em->clear();
        $stored = $this->em->find(FixtureLetter::class, $letter->id);

        self::assertSame(['copies/letter.pdf'], $files);
        self::assertNotNull($stored);
        self::assertSame('Dear [erased], write to [erased]. Jana.', $stored->body);
        self::assertSame('[erased]', $stored->sender->displayName);
        self::assertSame('[erased]', $stored->sender->address->street);
        self::assertSame('CZ', $stored->sender->address->countryCode);
        self::assertSame('copies/letter.pdf', $stored->copyPath);
        self::assertSame('not-exported', $stored->secretHash);
        self::assertSame($this->jana->id(), $stored->partyId);
    }

    public function testEraseLoadsARecordOnlyReferencedSoFar(): void
    {
        $letter = $this->letter('Dear Jana Example.', $this->jana->id());
        $this->em->flush();
        $this->em->clear();
        $reference = $this->em->getReference(FixtureLetter::class, $letter->id);
        self::assertInstanceOf(FixtureLetter::class, $reference);

        self::assertTrue($this->personal()->eraseMentions($reference, $this->subject()));
        $this->personal()->erase($reference, $this->subject());
        $this->em->flush();
        $this->em->clear();

        $stored = $this->em->find(FixtureLetter::class, $letter->id);
        self::assertNotNull($stored);
        self::assertSame(['Dear [erased].', '[erased]'], [$stored->body, $stored->sender->displayName]);
    }

    public function testEraseKeepsTheNamedProperties(): void
    {
        $letter = $this->letter('Dear Jana Example.', $this->jana->id());

        $this->personal()->erase($letter, $this->subject(), ['sender']);

        self::assertSame('Dear [erased].', $letter->body);
        self::assertSame('Jana Example', $letter->sender->displayName);
    }

    public function testEraseMentionsChangesOnlyFreeText(): void
    {
        $letter = $this->letter('Ask jana example about it.');

        self::assertTrue($this->personal()->eraseMentions($letter, $this->subject()));
        self::assertSame('Ask [erased] about it.', $letter->body);
        self::assertSame('Jana Example', $letter->sender->displayName);
        self::assertFalse($this->personal()->eraseMentions($letter, $this->subject()));
    }

    private function subject(): DataSubject
    {
        return new DataSubject([$this->jana->id()], [], ['jana@example.com'], ['Jana Example']);
    }

    private function personal(): PersonalValues
    {
        return self::getContainer()->get(PersonalValues::class);
    }
}
