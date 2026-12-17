<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Privacy\Application\Erasure\Ledger;

use Foresi\Privacy\Application\Erasure\Ledger\LedgerLine;
use Foresi\Privacy\Domain\ErasureRunKind;
use Foresi\Shared\Contract\Privacy\FoundBy;
use Foresi\Shared\Contract\Privacy\FoundRecord;
use Foresi\Shared\Contract\Privacy\FoundRecords;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A line of the erasure ledger holds ids, never a label, and reads back as
 * it was written; a line this version did not write is refused.
 */
final class LedgerLineTest extends TestCase
{
    public function testALineReadsBackAsItWasWrittenWithoutTheLabelsOfTheRecords(): void
    {
        $line = LedgerLine::of(
            'run-1',
            'request-1',
            ErasureRunKind::Request,
            new \DateTimeImmutable('2026-12-15 10:00:00.250 UTC'),
            'user-1',
            ['party-1'],
            ['user-2'],
            [['letter', 'letter-2']],
            [
                'tests' => new FoundRecords(new FoundRecord('letter', 'letter-1', FoundBy::Contact, 'Dear Jana Example'), new FoundRecord('letter', 'letter-2', FoundBy::Mention, deletable: true)),
                'empty' => new FoundRecords(),
            ],
        );

        $json = $line->toJson();
        $read = LedgerLine::fromJson($json);

        self::assertStringNotContainsString('Jana', $json);
        self::assertStringNotContainsString("\n", $json, 'One line each.');
        self::assertEquals($line, $read);
        self::assertSame('2026-12-15T10:00:00.250+00:00', $read->at->format(\DATE_RFC3339_EXTENDED));
        self::assertEquals([
            'tests' => new FoundRecords(new FoundRecord('letter', 'letter-1', FoundBy::Contact), new FoundRecord('letter', 'letter-2', FoundBy::Mention, deletable: true)),
            'empty' => new FoundRecords(),
        ], $read->foundRecords());
    }

    public function testALineOfARetentionEndHasNoAuthorAndNothingToDelete(): void
    {
        $line = new LedgerLine('run-2', 'request-1', ErasureRunKind::RetentionEnd, new \DateTimeImmutable('2037-01-01 03:00 UTC'), null, [], ['user-1'], [], []);

        self::assertStringContainsString('"found":{}', $line->toJson(), 'No module is an empty map, not a list.');
        self::assertEquals($line, LedgerLine::fromJson($line->toJson()));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function invalid(): iterable
    {
        $valid = ['v' => 1, 'id' => 'run-1', 'request' => 'request-1', 'kind' => 'request', 'at' => '2026-12-15T10:00:00.000+00:00', 'by' => null, 'parties' => [], 'users' => [], 'delete' => [], 'found' => []];
        $json = static fn (array $change): string => json_encode([...$valid, ...$change], \JSON_THROW_ON_ERROR);

        yield 'not JSON' => ['{"v":', 'The line is not JSON'];
        yield 'not an object' => ['"text"', 'The line is not of ledger version 1.'];
        yield 'another version' => [$json(['v' => 2]), 'The line is not of ledger version 1.'];
        yield 'no id' => [$json(['id' => '']), 'The line has no id.'];
        yield 'a request that is no text' => [$json(['request' => 7]), 'The line has no request.'];
        yield 'no time' => [$json(['at' => '15 December']), 'The line has no valid time or kind.'];
        yield 'another kind' => [$json(['kind' => 'manual']), 'The line has no valid time or kind.'];
        yield 'parties not a list' => [$json(['parties' => ['a' => 'party-1']]), 'The line has no list of parties.'];
        yield 'parties not ids' => [$json(['parties' => [1]]), 'The parties are not ids.'];
        yield 'no users' => [$json(['users' => null]), 'The line has no list of users.'];
        yield 'a deletion of one part' => [$json(['delete' => [['letter']]]), 'A record to delete is not a record and an id.'];
        yield 'a deletion that is no list' => [$json(['delete' => ['letter:1']]), 'A record to delete is not a record and an id.'];
        yield 'found by no module' => [$json(['found' => [[['record' => 'letter', 'id' => '1', 'by' => 'contact', 'deletable' => false]]]]), 'The found records are not listed by module.'];
        yield 'found records that are no list' => [$json(['found' => ['tests' => 'letter']]), 'The found records are not listed by module.'];
        yield 'found by an unknown way' => [$json(['found' => ['tests' => [['record' => 'letter', 'id' => '1', 'by' => 'guess', 'deletable' => false]]]]), 'A found record of tests is not valid.'];
        yield 'found without a way' => [$json(['found' => ['tests' => [['record' => 'letter', 'id' => '1', 'deletable' => false]]]]), 'A found record of tests is not valid.'];
        yield 'found without an id' => [$json(['found' => ['tests' => [['record' => 'letter', 'by' => 'contact', 'deletable' => false]]]]), 'A found record of tests is not valid.'];
        yield 'found without a record' => [$json(['found' => ['tests' => [['id' => '1', 'by' => 'contact', 'deletable' => false]]]]), 'A found record of tests is not valid.'];
        yield 'found not saying whether deletable' => [$json(['found' => ['tests' => [['record' => 'letter', 'id' => '1', 'by' => 'contact', 'deletable' => 'no']]]]), 'A found record of tests is not valid.'];
        yield 'found record that is text' => [$json(['found' => ['tests' => ['letter']]]), 'A found record of tests is not valid.'];
    }

    #[DataProvider('invalid')]
    public function testALineThisVersionDidNotWriteIsRefused(string $json, string $message): void
    {
        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessageIsOrContains($message);

        LedgerLine::fromJson($json);
    }

    public function testAnAuthorThatIsNoTextReadsAsNone(): void
    {
        $line = LedgerLine::fromJson('{"v":1,"id":"run-1","request":"request-1","kind":"request","at":"2026-12-15T10:00:00.000+00:00","by":5,"parties":[],"users":[],"delete":[],"found":{}}');

        self::assertNull($line->by);
    }
}
