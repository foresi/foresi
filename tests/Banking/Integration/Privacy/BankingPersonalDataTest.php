<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Banking\Integration\Privacy;

use Foresi\Banking\Contract\BankStatement;
use Foresi\Banking\Contract\MovementDirection;
use Foresi\Banking\Contract\MovementProvenance;
use Foresi\Banking\Contract\MovementTrust;
use Foresi\Banking\Domain\BankMovement;
use Foresi\Banking\Domain\InboundMessage;
use Foresi\Banking\Domain\MovementState;
use Foresi\Banking\Domain\ReceivedStatement;
use Foresi\Banking\Domain\UnmatchedReason;
use Foresi\Banking\Integration\Privacy\BankingPersonalData;
use Foresi\Country\CountryBundle;
use Foresi\Country\Integration\Privacy\CzechRepublic\CzechRetentionRules;
use Foresi\Mail\Domain\InboundAddress;
use Foresi\Mail\Domain\InboundChannel;
use Foresi\Mail\Domain\MailMessage;
use Foresi\Privacy\Contract\PersonalValues;
use Foresi\Privacy\Contract\RecordValues;
use Foresi\Privacy\Contract\RetainedDocument;
use Foresi\Privacy\Contract\Retention;
use Foresi\Shared\Contract\Privacy\DataSubject;
use Foresi\Shared\Contract\Privacy\ErasureContext;
use Foresi\Shared\Contract\Privacy\ErasureOutcome;
use Foresi\Shared\Contract\Privacy\FoundBy;
use Foresi\Shared\Contract\Privacy\FoundRecord;
use Foresi\Shared\Contract\Privacy\FoundRecords;
use Foresi\Shared\Contract\Privacy\RecordErasure;
use Foresi\Shared\Domain\Currency;
use Foresi\Shared\Domain\Id;
use Foresi\Tests\Banking\Support\BankingTestCase;
use Foresi\Tests\Support\Privacy\InMemoryPersonalDataExport;

/**
 * Jana Nováková pays the firm, uploads its statements and sends it bank mail.
 * The movements, statements and mails about her are found, each for its
 * reason, and those of others are not. The test firm is Czech: what it keeps
 * is kept 10 years from the end of the year of the record.
 */
final class BankingPersonalDataTest extends BankingTestCase
{
    private const string HASH = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private BankingPersonalData $source;
    private string $janaUser;
    private string $otherUser;
    private InboundAddress $address;
    private int $movementCount = 0;

    /** @var list<array{string, string, RetainedDocument, ?\DateTimeImmutable}> what the source retained, by kind, id, document and date */
    private array $retainedAs = [];

    protected function setUp(): void
    {
        parent::setUp();
        // Built here, as nothing asks the sources before the Privacy module does.
        $this->source = new BankingPersonalData($this->em, self::getContainer()->get(RecordValues::class), self::getContainer()->get(PersonalValues::class), $this->recordingRetention());
        $this->janaUser = Id::generate();
        $this->otherUser = Id::generate();
        $this->address = new InboundAddress('bank_feed', null, 'Bank', self::HASH, null, new \DateTimeImmutable('2026-11-20 09:00:00'));
        $this->em->persist($this->address);
        $this->em->flush();
    }

    public function testFindsTheMovementsWhoseCounterpartyOrMessageNamesThePerson(): void
    {
        $paid = $this->movement('JANA Nováková', 'Invoice 2026001');
        $mentioned = $this->movement('Example Customer a.s.', 'For jana.novakova@example.com');
        $this->movement('Example Customer a.s.', 'Invoice 2026002');
        $this->movement(null, null);
        $this->em->flush();

        $found = $this->source->find($this->jana());

        self::assertEquals($this->sorted([
            new FoundRecord('bank_movement', $paid->id(), FoundBy::Mention),
            new FoundRecord('bank_movement', $mentioned->id(), FoundBy::Mention),
        ]), $this->sorted($found->all()));
    }

    public function testFindsTheStatementsTheUserUploaded(): void
    {
        $uploaded = $this->statement($this->janaUser);
        $this->statement($this->otherUser);
        $this->em->flush();

        $found = $this->source->find(new DataSubject([], [$this->janaUser, 'not a uuid']));

        self::assertEquals([new FoundRecord('bank_statement', $uploaded->id(), FoundBy::User)], $found->all());
    }

    public function testFindsTheBankMailsThePersonSentOrThatMentionThem(): void
    {
        $sent = $this->message('Jana.Novakova@Example.com', null);
        $failed = $this->message('bank@example.com', 'Unknown account of Jana Nováková');
        $both = $this->message('jana.novakova@example.com', 'Unknown account of Jana Nováková');
        $this->message('bank@example.com', 'Unknown account');
        $this->em->flush();

        $found = $this->source->find($this->jana());

        self::assertEquals($this->sorted([
            new FoundRecord('inbound_message', $sent->id(), FoundBy::EmailAddress),
            new FoundRecord('inbound_message', $failed->id(), FoundBy::Mention),
            new FoundRecord('inbound_message', $both->id(), FoundBy::EmailAddress),
        ]), $this->sorted($found->all()));
    }

    public function testFindsNothingOfOthersNorWithoutNames(): void
    {
        $this->movement('Jana Nováková', null);
        $statement = $this->statement($this->otherUser);
        $this->message('bank@example.com', 'Unknown account of Jana Nováková');
        $this->em->flush();

        self::assertTrue($this->source->find(new DataSubject([Id::generate()], [$this->janaUser]))->isEmpty());
        self::assertEquals([new FoundRecord('bank_statement', $statement->id(), FoundBy::User)], $this->source->find(new DataSubject([], [$this->otherUser]))->all());
    }

    public function testExportsTheFoundRecords(): void
    {
        $movement = $this->movement('Jana Nováková', 'Invoice 2026001');
        $again = $this->movement('Jana Nováková', 'Invoice 2026002');
        $statement = $this->statement($this->janaUser);
        $message = $this->message('jana.novakova@example.com', null);
        $this->movement('Example Customer a.s.', null);
        $this->em->flush();
        $this->em->clear();
        $subject = $this->jana();
        $export = new InMemoryPersonalDataExport();

        $this->source->export($subject, $this->source->find($subject), $export);

        self::assertSame(['bank_movement', 'bank_statement', 'inbound_message'], array_keys($export->records));
        self::assertEqualsCanonicalizing([$movement->id(), $again->id()], array_keys($export->records['bank_movement']));
        self::assertSame('Jana Nováková', $export->valuesOf('bank_movement', $movement->id())['counter_name'] ?? null);
        self::assertSame('Invoice 2026001', $export->valuesOf('bank_movement', $movement->id())['message'] ?? null);
        self::assertSame($this->janaUser, $export->valuesOf('bank_statement', $statement->id())['actor_id'] ?? null);
        self::assertSame($message->mailMessageId(), $export->valuesOf('inbound_message', $message->id())['mail_message_id'] ?? null);
        self::assertSame([], $export->files);
    }

    public function testErasureKeepsTheMovementsStatementsAndBankMailsUnchangedToTheEndOfTheirPeriod(): void
    {
        if (!class_exists(CountryBundle::class)) {
            self::markTestSkipped('The periods are those of the rules of the Country module.');
        }
        $movement = $this->movement('Jana Nováková', 'For jana.novakova@example.com', '2025-12-31');
        $statement = $this->statement($this->janaUser, '2025-12-31');
        $undated = $this->statement($this->janaUser);
        $sent = $this->message('jana.novakova@example.com', null, '2025-12-31 23:30:00');
        $failed = $this->message('bank@example.com', 'Unknown account of Jana Nováková');
        $this->em->flush();
        $found = $this->source->find($this->jana());
        $before = $this->rows();
        $this->em->clear();
        $context = new ErasureContext(Id::generate(), new \DateTimeImmutable('2026-11-20 12:00:00'));

        $outcome = $this->erase($this->jana(), $found, $context);

        $basis = CzechRetentionRules::LEGAL_BASIS;
        $expected = [
            ['bank_movement', $movement->id(), $basis, '2035-12-31'],
            ['bank_statement', $statement->id(), $basis, '2035-12-31'],
            ['bank_statement', $undated->id(), $basis, '2036-12-31'],
            ['inbound_message', $sent->id(), $basis, '2035-12-31'],
            ['inbound_message', $failed->id(), $basis, '2036-12-31'],
        ];
        $retained = array_map(static fn (RecordErasure $record): array => [$record->record, $record->id, $record->legalBasis, $record->retainedUntil?->format('Y-m-d')], $outcome->retained());
        sort($expected);
        sort($retained);
        self::assertSame($expected, $retained);
        self::assertCount(5, $outcome->records);
        $dated = array_map(static fn (array $call): array => [$call[0], $call[1], $call[2], $call[3]?->format('Y-m-d H:i')], $this->retainedAs);
        $expectedDates = [
            ['bank_movement', $movement->id(), RetainedDocument::BankMovement, '2025-12-31 00:00'],
            ['bank_statement', $statement->id(), RetainedDocument::BankMovement, '2025-12-31 00:00'],
            ['bank_statement', $undated->id(), RetainedDocument::BankMovement, '2026-11-20 10:00'],
            ['inbound_message', $sent->id(), RetainedDocument::BankMovement, '2025-12-31 23:30'],
            ['inbound_message', $failed->id(), RetainedDocument::BankMovement, '2026-11-20 10:00'],
        ];
        usort($dated, static fn (array $a, array $b): int => [$a[0], $a[1]] <=> [$b[0], $b[1]]);
        usort($expectedDates, static fn (array $a, array $b): int => [$a[0], $a[1]] <=> [$b[0], $b[1]]);
        self::assertSame($expectedDates, $dated, 'A movement by its booking, a statement by the end of its period or its arrival, a bank mail by its arrival.');
        self::assertSame($before, $this->rows());
        self::assertSame([], $context->workAfterwards());
    }

    public function testWhenTheirPeriodEndsTheCounterpartyMessageAndFailureAreErasedAndTheAmountsStay(): void
    {
        $movement = $this->movement('Jana Nováková', 'For jana.novakova@example.com', '2025-12-31');
        $silent = $this->movement(null, null);
        $statement = $this->statement($this->janaUser, '2025-12-31');
        $failed = $this->message('bank@example.com', 'Unknown account of Jana Nováková');
        $sent = $this->message('jana.novakova@example.com', null);
        $other = $this->movement('Example Customer a.s.', 'Invoice 2026002');
        $this->em->flush();
        $before = $this->rows();
        $this->em->clear();
        $gone = Id::generate();
        $found = new FoundRecords(
            new FoundRecord('bank_movement', $gone, FoundBy::Contact),
            new FoundRecord('bank_movement', $movement->id(), FoundBy::Contact),
            new FoundRecord('bank_movement', $silent->id(), FoundBy::Contact),
            new FoundRecord('bank_statement', $statement->id(), FoundBy::Contact),
            new FoundRecord('inbound_message', $failed->id(), FoundBy::Contact),
            new FoundRecord('inbound_message', $sent->id(), FoundBy::Contact),
        );
        $context = new ErasureContext(Id::generate(), new \DateTimeImmutable('2036-01-01 03:00:00'), retentionEnded: true);

        $outcome = $this->erase(new DataSubject([Id::generate()], [$this->janaUser]), $found, $context);

        self::assertEquals([
            RecordErasure::deleted('bank_movement', $gone),
            RecordErasure::erased('bank_movement', $movement->id()),
            RecordErasure::erased('bank_movement', $silent->id()),
            RecordErasure::erased('bank_statement', $statement->id()),
            RecordErasure::erased('inbound_message', $failed->id()),
            RecordErasure::erased('inbound_message', $sent->id()),
        ], $outcome->records, 'A record no longer there does not stop the erasure of the others.');
        self::assertSame([], $this->retainedAs);
        $after = $this->rows();
        $erased = $this->row($after, 'bank_movement', $movement->id());
        self::assertSame(['[erased]', '[erased]', '[erased]', '[erased]'], [$erased['counter_name'], $erased['counter_account'], $erased['counter_iban'], $erased['message']]);
        self::assertSame([10000, '2025-12-31', '2026001'], [$erased['amount_minor'], $erased['booked_on'], $erased['variable_symbol']], 'The amount, the day and the symbol stay.');
        $silentRow = $this->row($after, 'bank_movement', $silent->id());
        self::assertSame([null, null], [$silentRow['counter_name'], $silentRow['message']], 'A missing value stays missing.');
        self::assertSame('[erased]', $this->row($after, 'inbound_message', $failed->id())['failure_detail']);
        self::assertNull($this->row($after, 'inbound_message', $sent->id())['failure_detail']);
        self::assertSame($this->row($before, 'bank_statement', $statement->id()), $this->row($after, 'bank_statement', $statement->id()), 'A statement holds nothing of the person but the user who uploaded it.');
        self::assertSame($this->row($before, 'bank_movement', $other->id()), $this->row($after, 'bank_movement', $other->id()));
        self::assertSame([], $context->workAfterwards());
    }

    public function testARecordNoLongerThereIsDeleted(): void
    {
        $gone = [Id::generate(), Id::generate(), Id::generate()];
        $found = new FoundRecords(
            new FoundRecord('bank_movement', $gone[0], FoundBy::Mention),
            new FoundRecord('bank_statement', $gone[1], FoundBy::User),
            new FoundRecord('inbound_message', $gone[2], FoundBy::EmailAddress),
        );

        $outcome = $this->erase($this->jana(), $found, new ErasureContext(Id::generate(), new \DateTimeImmutable('2026-11-20 12:00:00')));

        self::assertEquals([
            RecordErasure::deleted('bank_movement', $gone[0]),
            RecordErasure::deleted('bank_statement', $gone[1]),
            RecordErasure::deleted('inbound_message', $gone[2]),
        ], $outcome->records);
        self::assertSame([], $this->retainedAs);
    }

    public function testRefusesARecordItNeverKeeps(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessageIsOrContains('Banking keeps no record "bank_feed".');

        $this->source->erase($this->jana(), new FoundRecords(new FoundRecord('bank_feed', Id::generate(), FoundBy::Contact)), new ErasureContext(Id::generate(), new \DateTimeImmutable('2026-11-20 12:00:00')));
    }

    public function testRefusesARecordItNeverKeepsWhenItsPeriodEnds(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessageIsOrContains('Banking keeps no record "bank_feed".');

        $this->source->erase($this->jana(), new FoundRecords(new FoundRecord('bank_feed', Id::generate(), FoundBy::Contact)), new ErasureContext(Id::generate(), new \DateTimeImmutable('2036-01-01 03:00:00'), retentionEnded: true));
    }

    private function erase(DataSubject $subject, FoundRecords $found, ErasureContext $context): ErasureOutcome
    {
        return $this->em->wrapInTransaction(function () use ($subject, $found, $context): ErasureOutcome {
            $outcome = $this->source->erase($subject, $found, $context);
            $this->em->flush();

            return $outcome;
        });
    }

    /**
     * Foresi's retention, recording what the source asked of it.
     */
    private function recordingRetention(): Retention
    {
        $retention = self::getContainer()->get(Retention::class);
        $record = function (string $record, string $id, RetainedDocument $document, ?\DateTimeImmutable $dated): void {
            $this->retainedAs[] = [$record, $id, $document, $dated];
        };

        return new readonly class($retention, $record) implements Retention {
            /**
             * @param \Closure(string, string, RetainedDocument, ?\DateTimeImmutable): void $record
             */
            public function __construct(private Retention $retention, private \Closure $record)
            {
            }

            public function retained(string $record, string $id, RetainedDocument $document, ?\DateTimeImmutable $dated): RecordErasure
            {
                ($this->record)($record, $id, $document, $dated);

                return $this->retention->retained($record, $id, $document, $dated);
            }
        };
    }

    /**
     * @param array<string, list<array<string, mixed>>> $rows
     *
     * @return array<string, mixed>
     */
    private function row(array $rows, string $table, string $id): array
    {
        return array_find($rows[$table], static fn (array $row): bool => $row['id'] === $id) ?? [];
    }

    private function jana(): DataSubject
    {
        return new DataSubject([Id::generate()], [$this->janaUser], ['jana.novakova@example.com'], ['Jana Nováková']);
    }

    private function movement(?string $counterName, ?string $message, string $bookedOn = '2026-11-20'): BankMovement
    {
        $movement = new BankMovement($this->account, null, MovementDirection::Incoming, $this->czk('100'), new \DateTimeImmutable($bookedOn), '123456789/0800', self::COUNTER_IBAN, $counterName, '2026001', null, null, $message, null, hash('sha256', (string) ++$this->movementCount), MovementTrust::Verified, 'dmarc', MovementState::Unmatched, UnmatchedReason::NoInvoice);
        $this->em->persist($movement);

        return $movement;
    }

    private function statement(string $actor, ?string $periodTo = null): ReceivedStatement
    {
        $to = null === $periodTo ? null : new \DateTimeImmutable($periodTo);
        $statement = new ReceivedStatement($this->account, new BankStatement($this->account->iban(), Currency::of('CZK'), [], from: $to?->modify('first day of this month'), to: $to), MovementProvenance::uploaded('test.json', $actor), self::HASH, 'statement.json', new \DateTimeImmutable('2026-11-20 10:00:00'));
        $this->em->persist($statement);

        return $statement;
    }

    private function message(string $from, ?string $failure, string $received = '2026-11-20 10:00:00'): InboundMessage
    {
        $id = Id::generate();
        $this->em->persist(new MailMessage($id, $this->address, InboundChannel::Imap, hash('sha256', $id), 'raw/'.$id, self::HASH, 10, null, null, [], $from, 'Payment', null, new \DateTimeImmutable($received), 'verified', null));
        $message = new InboundMessage($id, Id::generate(), $id);
        $this->em->persist($message);
        $this->em->flush();
        $this->em->getConnection()->executeStatement('UPDATE inbound_message SET failure_detail = ? WHERE id = ?', [$failure, $id]);

        return $message;
    }

    /**
     * @param list<FoundRecord> $records
     *
     * @return list<FoundRecord>
     */
    private function sorted(array $records): array
    {
        usort($records, static fn (FoundRecord $a, FoundRecord $b): int => [$a->record, $a->id] <=> [$b->record, $b->id]);

        return $records;
    }

    /**
     * @return array<string, list<array<string, mixed>>>
     */
    private function rows(): array
    {
        $rows = [];
        foreach (['bank_movement', 'bank_statement', 'inbound_message'] as $table) {
            $rows[$table] = $this->em->getConnection()->fetchAllAssociative('SELECT * FROM '.$table.' ORDER BY id');
        }

        return $rows;
    }
}
