<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Privacy\Infrastructure\File;

use Foresi\Privacy\Application\Erasure\Ledger\LedgerLine;
use Foresi\Privacy\Domain\ErasureRunKind;
use Foresi\Privacy\Infrastructure\File\JsonlErasureLedger;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * The ledger file in the share directory: one JSON line per erasure,
 * appended, read back oldest first.
 */
final class JsonlErasureLedgerTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/foresi-erasure-ledger-'.bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        new Filesystem()->chmod($this->dir, 0o700, 0, true);
        new Filesystem()->remove($this->dir);
    }

    public function testLinesAreAppendedToANewFileAndReadBackOldestFirst(): void
    {
        $ledger = new JsonlErasureLedger($this->dir.'/privacy/erasures.jsonl');
        self::assertSame([], iterator_to_array($ledger->lines(), false), 'No file is no erasure.');

        $ledger->append($this->line('run-1'));
        $ledger->append($this->line('run-2'));

        self::assertSame(['run-1', 'run-2'], array_map(static fn (LedgerLine $line): string => $line->id, iterator_to_array($ledger->lines(), false)));
        self::assertSame($this->line('run-1')->toJson()."\n".$this->line('run-2')->toJson()."\n", file_get_contents($this->dir.'/privacy/erasures.jsonl'));
    }

    public function testBlankLinesAreSkippedAndAnInvalidLineStopsTheReadingWithItsNumber(): void
    {
        mkdir($this->dir, 0o700, true);
        file_put_contents($this->dir.'/erasures.jsonl', $this->line('run-1')->toJson()."\n\n{\"v\":2}\n".$this->line('run-3')->toJson()."\n");
        $read = [];

        try {
            foreach (new JsonlErasureLedger($this->dir.'/erasures.jsonl')->lines() as $line) {
                $read[] = $line->id;
            }
            self::fail('An invalid line is not skipped.');
        } catch (\RuntimeException $invalid) {
            self::assertSame(\sprintf('Line 3 of the erasure ledger %s/erasures.jsonl is not valid: The line is not of ledger version 1.', $this->dir), $invalid->getMessage());
            self::assertInstanceOf(\UnexpectedValueException::class, $invalid->getPrevious());
        }
        self::assertSame(['run-1'], $read);
    }

    public function testALedgerThatCannotBeWrittenSaysSo(): void
    {
        mkdir($this->dir, 0o500, true);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageIsOrContains(\sprintf('The directory of the erasure ledger %s/privacy could not be created.', $this->dir));

        new JsonlErasureLedger($this->dir.'/privacy/erasures.jsonl')->append($this->line('run-1'));
    }

    public function testAFileThatCannotBeOpenedSaysSo(): void
    {
        mkdir($this->dir.'/erasures.jsonl', 0o700, true);

        try {
            new JsonlErasureLedger($this->dir.'/erasures.jsonl')->append($this->line('run-1'));
            self::fail('A directory is not a ledger.');
        } catch (\RuntimeException $failure) {
            self::assertSame(\sprintf('The erasure ledger %s/erasures.jsonl could not be opened.', $this->dir), $failure->getMessage());
        }
    }

    public function testAFileThatCannotBeReadSaysSo(): void
    {
        mkdir($this->dir, 0o700, true);
        file_put_contents($this->dir.'/erasures.jsonl', '');
        chmod($this->dir.'/erasures.jsonl', 0o200);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageIsOrContains(\sprintf('The erasure ledger %s/erasures.jsonl could not be read.', $this->dir));

        iterator_to_array(new JsonlErasureLedger($this->dir.'/erasures.jsonl')->lines());
    }

    private function line(string $id): LedgerLine
    {
        return new LedgerLine($id, 'request-1', ErasureRunKind::Request, new \DateTimeImmutable('2026-12-15 10:00 UTC'), null, ['party-1'], [], [], ['tests' => [['record' => 'letter', 'id' => 'letter-1', 'by' => 'contact', 'deletable' => false]]]);
    }
}
