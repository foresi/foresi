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
use Foresi\Mail\Domain\InboundAddress;
use Foresi\Mail\Domain\InboundChannel;
use Foresi\Mail\Domain\MailMessage;
use Foresi\Privacy\Contract\RecordValues;
use Foresi\Shared\Contract\Privacy\DataSubject;
use Foresi\Shared\Contract\Privacy\ErasureContext;
use Foresi\Shared\Contract\Privacy\ErasureOutcome;
use Foresi\Shared\Contract\Privacy\FoundBy;
use Foresi\Shared\Contract\Privacy\FoundRecord;
use Foresi\Shared\Contract\Privacy\RecordErasure;
use Foresi\Shared\Domain\Currency;
use Foresi\Shared\Domain\Id;
use Foresi\Tests\Banking\Support\BankingTestCase;
use Foresi\Tests\Support\Privacy\InMemoryPersonalDataExport;

/**
 * Jana Nováková pays the firm, uploads its statements and sends it bank mail.
 * The movements, statements and mails about her are found, each for its
 * reason, and those of others are not.
 */
final class BankingPersonalDataTest extends BankingTestCase
{
    private const string HASH = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private BankingPersonalData $source;
    private string $janaUser;
    private string $otherUser;
    private InboundAddress $address;
    private int $movementCount = 0;

    protected function setUp(): void
    {
        parent::setUp();
        // Built here, as nothing asks the sources before the Privacy module does.
        $this->source = new BankingPersonalData($this->em, self::getContainer()->get(RecordValues::class));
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

    public function testErasureKeepsTheMovementsStatementsAndBankMailsUnchanged(): void
    {
        $movement = $this->movement('Jana Nováková', 'For jana.novakova@example.com');
        $statement = $this->statement($this->janaUser);
        $sent = $this->message('jana.novakova@example.com', null);
        $failed = $this->message('bank@example.com', 'Unknown account of Jana Nováková');
        $this->em->flush();
        $found = $this->source->find($this->jana());
        $before = $this->rows();
        $this->em->clear();
        $context = new ErasureContext(Id::generate(), new \DateTimeImmutable('2026-11-20 12:00:00'));

        $outcome = $this->em->wrapInTransaction(function () use ($found, $context): ErasureOutcome {
            $outcome = $this->source->erase($this->jana(), $found, $context);
            $this->em->flush();

            return $outcome;
        });

        $expected = [];
        foreach ([['bank_movement', $movement->id()], ['bank_statement', $statement->id()], ['inbound_message', $sent->id()], ['inbound_message', $failed->id()]] as [$record, $id]) {
            $expected[] = [$record, $id, 'Accounting and tax records (VAT Act § 35(2), Accounting Act § 31(2))'];
        }
        $retained = array_map(static fn (RecordErasure $record): array => [$record->record, $record->id, $record->legalBasis], $outcome->retained());
        sort($expected);
        sort($retained);
        self::assertSame($expected, $retained);
        self::assertCount(4, $outcome->records);
        self::assertNull($outcome->records[0]->retainedUntil);
        self::assertSame($before, $this->rows());
        self::assertSame([], $context->workAfterwards());
    }

    private function jana(): DataSubject
    {
        return new DataSubject([Id::generate()], [$this->janaUser], ['jana.novakova@example.com'], ['Jana Nováková']);
    }

    private function movement(?string $counterName, ?string $message): BankMovement
    {
        $movement = new BankMovement($this->account, null, MovementDirection::Incoming, $this->czk('100'), new \DateTimeImmutable('2026-11-20'), '123456789/0800', self::COUNTER_IBAN, $counterName, '2026001', null, null, $message, null, hash('sha256', (string) ++$this->movementCount), MovementTrust::Verified, 'dmarc', MovementState::Unmatched, UnmatchedReason::NoInvoice);
        $this->em->persist($movement);

        return $movement;
    }

    private function statement(string $actor): ReceivedStatement
    {
        $statement = new ReceivedStatement($this->account, new BankStatement($this->account->iban(), Currency::of('CZK'), []), MovementProvenance::uploaded('test.json', $actor), self::HASH, 'statement.json', new \DateTimeImmutable('2026-11-20 10:00:00'));
        $this->em->persist($statement);

        return $statement;
    }

    private function message(string $from, ?string $failure): InboundMessage
    {
        $id = Id::generate();
        $this->em->persist(new MailMessage($id, $this->address, InboundChannel::Imap, hash('sha256', $id), 'raw/'.$id, self::HASH, 10, null, null, [], $from, 'Payment', null, new \DateTimeImmutable('2026-11-20 10:00:00'), 'verified', null));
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
