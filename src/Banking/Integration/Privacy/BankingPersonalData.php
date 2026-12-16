<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Banking\Integration\Privacy;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Foresi\Banking\Domain\BankMovement;
use Foresi\Banking\Domain\InboundMessage;
use Foresi\Banking\Domain\ReceivedStatement;
use Foresi\Privacy\Contract\Mentions;
use Foresi\Privacy\Contract\RecordValues;
use Foresi\Shared\Contract\Privacy\DataSubject;
use Foresi\Shared\Contract\Privacy\ErasureContext;
use Foresi\Shared\Contract\Privacy\ErasureOutcome;
use Foresi\Shared\Contract\Privacy\FoundBy;
use Foresi\Shared\Contract\Privacy\FoundRecord;
use Foresi\Shared\Contract\Privacy\FoundRecords;
use Foresi\Shared\Contract\Privacy\PersonalDataExport;
use Foresi\Shared\Contract\Privacy\PersonalDataSource;
use Foresi\Shared\Contract\Privacy\RecordErasure;
use Foresi\Shared\Domain\Id;

/**
 * The bank records about a person: the movements whose counterparty or
 * message names them, the statements they uploaded, and the bank mails they
 * sent or whose failure mentions them. A movement names its counterparty by
 * name and account only, and Party shares no contact's accounts, so the name
 * is what finds it.
 *
 * Erasure keeps them all unchanged: a movement, a statement and the bank mail
 * it came from are accounting records.
 */
final readonly class BankingPersonalData implements PersonalDataSource
{
    public const string MOVEMENT = 'bank_movement';
    public const string STATEMENT = 'bank_statement';
    public const string INBOUND_MESSAGE = 'inbound_message';

    /** What keeps the movements, the statements and the bank mails unchanged. */
    private const string LEGAL_BASIS = 'Accounting and tax records (VAT Act § 35(2), Accounting Act § 31(2))';

    /** Ids per query at most, well below the parameter limits of the databases. */
    private const int CHUNK = 500;

    public function __construct(
        private EntityManagerInterface $em,
        private RecordValues $values,
    ) {
    }

    public function find(DataSubject $subject): FoundRecords
    {
        $patterns = Mentions::patterns($subject);
        $found = [];
        foreach ($this->ids('SELECT id FROM bank_statement WHERE actor_id IN (?)', Id::onlyUuids($subject->userIds)) as $id) {
            $found[] = new FoundRecord(self::STATEMENT, $id, FoundBy::User);
        }
        foreach ($this->ids('SELECT i.id FROM inbound_message i JOIN mail_message m ON m.id = i.mail_message_id WHERE LOWER(m.from_address) IN (?)', $subject->emailAddresses) as $id) {
            $found[] = new FoundRecord(self::INBOUND_MESSAGE, $id, FoundBy::EmailAddress);
        }
        foreach ($this->mentioning('SELECT id FROM bank_movement WHERE %s', ['counter_name', 'message'], $patterns) as $id) {
            $found[] = new FoundRecord(self::MOVEMENT, $id, FoundBy::Mention);
        }
        foreach ($this->mentioning('SELECT id FROM inbound_message WHERE %s', ['failure_detail'], $patterns) as $id) {
            $found[] = new FoundRecord(self::INBOUND_MESSAGE, $id, FoundBy::Mention);
        }

        return new FoundRecords(...$found);
    }

    public function export(DataSubject $subject, FoundRecords $found, PersonalDataExport $export): void
    {
        foreach ($this->load(BankMovement::class, $found, self::MOVEMENT) as $movement) {
            $export->record(self::MOVEMENT, $movement->id(), $this->values->of($movement));
        }
        foreach ($this->load(ReceivedStatement::class, $found, self::STATEMENT) as $statement) {
            $export->record(self::STATEMENT, $statement->id(), $this->values->of($statement));
        }
        foreach ($this->load(InboundMessage::class, $found, self::INBOUND_MESSAGE) as $message) {
            $export->record(self::INBOUND_MESSAGE, $message->id(), $this->values->of($message));
        }
    }

    public function erase(DataSubject $subject, FoundRecords $found, ErasureContext $context): ErasureOutcome
    {
        return new ErasureOutcome(...array_map(
            static fn (FoundRecord $record): RecordErasure => RecordErasure::retained($record->record, $record->id, self::LEGAL_BASIS, null),
            $found->all(),
        ));
    }

    /**
     * The first column of a query whose one parameter is a list of values, asked in chunks.
     *
     * @param list<string> $values
     *
     * @return list<string>
     */
    private function ids(string $sql, array $values): array
    {
        $ids = [];
        foreach (array_chunk($values, self::CHUNK) as $chunk) {
            array_push($ids, ...$this->column($sql, [$chunk], [ArrayParameterType::STRING]));
        }

        return $ids;
    }

    /**
     * The first column of a query whose condition, put in for %s, is that one
     * of the expressions mentions the subject.
     *
     * @param list<string> $expressions
     * @param list<string> $patterns
     *
     * @return list<string>
     */
    private function mentioning(string $sql, array $expressions, array $patterns): array
    {
        if ([] === $patterns) {
            return [];
        }
        $conditions = [];
        $parameters = [];
        foreach ($patterns as $pattern) {
            foreach ($expressions as $expression) {
                $conditions[] = 'LOWER('.$expression.") LIKE ? ESCAPE '".Mentions::ESCAPE."'";
                $parameters[] = $pattern;
            }
        }

        return $this->column(\sprintf($sql, '('.implode(' OR ', $conditions).')'), $parameters);
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return list<T>
     */
    private function load(string $class, FoundRecords $found, string $record): array
    {
        $ids = array_map(static fn (FoundRecord $found): string => $found->id, $found->of($record));
        $entities = [];
        foreach (array_chunk($ids, self::CHUNK) as $chunk) {
            array_push($entities, ...$this->em->getRepository($class)->findBy(['id' => $chunk]));
        }

        return $entities;
    }

    /**
     * The first column of a query as text, an id or a missing value as "".
     *
     * @param list<mixed>              $parameters
     * @param list<ArrayParameterType> $types
     *
     * @return list<string>
     */
    private function column(string $sql, array $parameters, array $types = []): array
    {
        return array_map($this->text(...), $this->em->getConnection()->fetchFirstColumn($sql, $parameters, $types));
    }

    /**
     * A value the database returned, as text.
     */
    private function text(mixed $value): string
    {
        return \is_scalar($value) ? (string) $value : '';
    }
}
