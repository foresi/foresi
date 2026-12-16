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
use Foresi\Privacy\Contract\PersonalValues;
use Foresi\Privacy\Contract\RecordValues;
use Foresi\Shared\Contract\Privacy\DataSubject;
use Foresi\Shared\Contract\Privacy\ErasureContext;
use Foresi\Shared\Contract\Privacy\ErasureOutcome;
use Foresi\Shared\Contract\Privacy\FoundBy;
use Foresi\Shared\Contract\Privacy\FoundRecord;
use Foresi\Shared\Contract\Privacy\FoundRecords;
use Foresi\Shared\Contract\Privacy\PersonalData;
use Foresi\Shared\Contract\Privacy\PersonalDataExport;
use Foresi\Shared\Contract\Privacy\PersonalDataSource;
use Foresi\Shared\Contract\Privacy\RecordErasure;
use Foresi\Shared\Contract\Privacy\RetainedDocument;
use Foresi\Shared\Contract\Privacy\Retention;
use Foresi\Shared\Domain\Id;

/**
 * The bank records about a person: the movements whose counterparty or
 * message names them, the statements they uploaded, and the bank mails they
 * sent or whose failure mentions them. A movement names its counterparty by
 * name and account only, and Party shares no contact's accounts, so the name
 * is what finds it.
 *
 * Erasure keeps them all unchanged: a movement, a statement and the bank mail
 * it came from are accounting records, kept for the period of the firm's
 * country from the day the movement was booked, the last day of the
 * statement's period or the day the mail came. When that period ends, the
 * counterparty and the message of a movement and the failure of a bank mail
 * become PersonalData::ERASED; the amounts, the days and the user who uploaded
 * a statement, whom Identity keeps as a former user, stay.
 */
final readonly class BankingPersonalData implements PersonalDataSource
{
    public const string MOVEMENT = 'bank_movement';
    public const string STATEMENT = 'bank_statement';
    public const string INBOUND_MESSAGE = 'inbound_message';

    /** Ids per query at most, well below the parameter limits of the databases. */
    private const int CHUNK = 500;

    public function __construct(
        private EntityManagerInterface $em,
        private RecordValues $values,
        private PersonalValues $personal,
        private Retention $retention,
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
        $movements = $this->byId($this->load(BankMovement::class, $found, self::MOVEMENT));
        $statements = $this->byId($this->load(ReceivedStatement::class, $found, self::STATEMENT));
        $messages = $this->byId($this->load(InboundMessage::class, $found, self::INBOUND_MESSAGE));
        if ($context->retentionEnded) {
            return $this->eraseRetained($subject, $found, $movements, $statements, $messages);
        }
        $received = $this->receivedAt(array_keys($messages));

        return new ErasureOutcome(...array_map(fn (FoundRecord $record): RecordErasure => match ($record->record) {
            self::MOVEMENT => $this->retained($record, $movements[$record->id] ?? null, static fn (BankMovement $movement): \DateTimeImmutable => $movement->bookedOn()),
            self::STATEMENT => $this->retained($record, $statements[$record->id] ?? null, static fn (ReceivedStatement $statement): \DateTimeImmutable => $statement->periodTo() ?? $statement->receivedAt()),
            self::INBOUND_MESSAGE => $this->retained($record, $messages[$record->id] ?? null, static fn (InboundMessage $message): ?\DateTimeImmutable => $received[$message->id()] ?? null),
            default => throw new \LogicException(\sprintf('Banking keeps no record "%s".', $record->record)),
        }, $found->all()));
    }

    /**
     * A found record kept for the period of its country from its date, or
     * deleted when it is no longer there.
     *
     * @template T of object
     *
     * @param T|null                           $entity
     * @param \Closure(T): ?\DateTimeImmutable $dated
     */
    private function retained(FoundRecord $record, ?object $entity, \Closure $dated): RecordErasure
    {
        return null === $entity
            ? RecordErasure::deleted($record->record, $record->id)
            : $this->retention->retained($record->record, $record->id, RetainedDocument::BankMovement, $dated($entity));
    }

    /**
     * The records retained until their period ended, erased as records the
     * firm need not keep. The person's names are erased by now, so a message
     * or a failure that may name them is replaced whole.
     *
     * @param array<string, BankMovement>      $movements
     * @param array<string, ReceivedStatement> $statements
     * @param array<string, InboundMessage>    $messages
     */
    private function eraseRetained(DataSubject $subject, FoundRecords $found, array $movements, array $statements, array $messages): ErasureOutcome
    {
        $erasures = [];
        foreach ($found->all() as $record) {
            $entity = match ($record->record) {
                self::MOVEMENT => $movements[$record->id] ?? null,
                self::STATEMENT => $statements[$record->id] ?? null,
                self::INBOUND_MESSAGE => $messages[$record->id] ?? null,
                default => throw new \LogicException(\sprintf('Banking keeps no record "%s".', $record->record)),
            };
            if (null === $entity) {
                $erasures[] = RecordErasure::deleted($record->record, $record->id);

                continue;
            }
            if ($entity instanceof BankMovement) {
                $this->personal->erase($entity, $subject);
                $this->eraseWhole($entity, 'message');
            } elseif ($entity instanceof InboundMessage) {
                $this->eraseWhole($entity, 'failureDetail');
            }
            $erasures[] = RecordErasure::erased($record->record, $record->id);
        }

        return new ErasureOutcome(...$erasures);
    }

    /**
     * Replaces a text the entity holds by PersonalData::ERASED, through its
     * mapping, as PersonalValues erases a value; a missing text stays missing.
     */
    private function eraseWhole(object $entity, string $field): void
    {
        $metadata = $this->em->getClassMetadata($entity::class);
        if (null !== $metadata->getFieldValue($entity, $field)) {
            $metadata->setFieldValue($entity, $field, PersonalData::ERASED);
        }
    }

    /**
     * When the mails of the bank mails came, by the id of the bank mail.
     *
     * @param list<string> $ids
     *
     * @return array<string, \DateTimeImmutable>
     */
    private function receivedAt(array $ids): array
    {
        $received = [];
        foreach (array_chunk($ids, self::CHUNK) as $chunk) {
            $rows = $this->em->getConnection()->fetchAllKeyValue('SELECT i.id, m.received_at FROM inbound_message i JOIN mail_message m ON m.id = i.mail_message_id WHERE i.id IN (?)', [$chunk], [ArrayParameterType::STRING]);
            foreach ($rows as $id => $at) {
                $received[$this->text($id)] = new \DateTimeImmutable($this->text($at));
            }
        }

        return $received;
    }

    /**
     * @template T of BankMovement|ReceivedStatement|InboundMessage
     *
     * @param list<T> $entities
     *
     * @return array<string, T>
     */
    private function byId(array $entities): array
    {
        $byId = [];
        foreach ($entities as $entity) {
            $byId[$entity->id()] = $entity;
        }

        return $byId;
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
