<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Events\Integration\Privacy;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Types\Type;
use Doctrine\DBAL\Types\Types;
use Foresi\Events\Infrastructure\Dbal\EventLogTable as T;
use Foresi\Privacy\Contract\Mentions;
use Foresi\Shared\Contract\Privacy\DataSubject;
use Foresi\Shared\Contract\Privacy\ErasureContext;
use Foresi\Shared\Contract\Privacy\ErasureOutcome;
use Foresi\Shared\Contract\Privacy\FoundBy;
use Foresi\Shared\Contract\Privacy\FoundRecord;
use Foresi\Shared\Contract\Privacy\FoundRecords;
use Foresi\Shared\Contract\Privacy\PersonalDataExport;
use Foresi\Shared\Contract\Privacy\PersonalDataSource;
use Foresi\Shared\Contract\Privacy\RecordErasure;

/**
 * The events about a person: those whose subject is their contact or user,
 * that their user caused, or whose data names them, by an id, their name or
 * their e-mail address. The log holds rows, not entities, so the values of an
 * event are its columns.
 *
 * Erasure replaces the person's names and e-mail addresses in the data of
 * their events at once, rather than wait for the log to drop them after 30
 * days: the one change an event takes after it was written. The ids stay,
 * as everywhere else.
 */
final readonly class EventsPersonalData implements PersonalDataSource
{
    public const string EVENT = 'event';

    /** The columns of an event in an export. */
    private const array COLUMNS = [T::ID, T::NAME, T::VERSION, T::POSITION, T::OCCURRED_AT, T::SUBJECT_TYPE, T::SUBJECT_ID, T::DATA, T::CORRELATION_ID, T::ACTOR_KIND, T::USER_ID, T::API_TOKEN_ID];

    /** The data as text, the same on SQLite and PostgreSQL. */
    private const string DATA_TEXT = 'LOWER(CAST('.T::DATA.' AS TEXT))';

    /** Ids per query at most, well below the parameter limits of the databases. */
    private const int CHUNK = 500;

    public function __construct(private Connection $db)
    {
    }

    public function find(DataSubject $subject): FoundRecords
    {
        return new FoundRecords(
            ...$this->events([T::SUBJECT_ID], $subject->partyIds, FoundBy::Contact),
            ...$this->events([T::SUBJECT_ID, T::USER_ID], $subject->userIds, FoundBy::User),
            ...$this->mentioning([...Mentions::patterns($subject), ...$this->jsonMentions($subject)]),
        );
    }

    public function export(DataSubject $subject, FoundRecords $found, PersonalDataExport $export): void
    {
        $platform = $this->db->getDatabasePlatform();
        $rows = $this->db->fetchAllAssociative(
            \sprintf('SELECT %s FROM %s WHERE %s IN (?) ORDER BY %s', implode(', ', self::COLUMNS), T::LOG, T::ID, T::OCCURRED_AT),
            [array_map(static fn (FoundRecord $one): string => $one->id, $found->of(self::EVENT))],
            [ArrayParameterType::STRING],
        );
        foreach ($rows as $row) {
            $values = [];
            foreach (self::COLUMNS as $column) {
                $values[$column] = $row[$column];
            }
            $occurred = Type::getType(Types::DATETIME_IMMUTABLE)->convertToPHPValue($row[T::OCCURRED_AT], $platform);
            $values[T::OCCURRED_AT] = $occurred instanceof \DateTimeImmutable ? $occurred->format('Y-m-d\TH:i:s.uP') : null;
            $values[T::DATA] = Type::getType(Types::JSON)->convertToPHPValue($row[T::DATA], $platform);
            $export->record(self::EVENT, $this->text($row[T::ID]), $values);
        }
    }

    public function erase(DataSubject $subject, FoundRecords $found, ErasureContext $context): ErasureOutcome
    {
        $ids = array_map(static fn (FoundRecord $one): string => $one->id, $found->of(self::EVENT));
        $json = Type::getType(Types::JSON);
        $platform = $this->db->getDatabasePlatform();
        $stored = [];
        foreach (array_chunk($ids, self::CHUNK) as $chunk) {
            $rows = $this->db->fetchAllAssociative(\sprintf('SELECT %s, %s FROM %s WHERE %s IN (?)', T::ID, T::DATA, T::LOG, T::ID), [$chunk], [ArrayParameterType::STRING]);
            foreach ($rows as $row) {
                $id = $this->text($row[T::ID]);
                $stored[$id] = true;
                $data = $json->convertToPHPValue($row[T::DATA], $platform);
                $erased = Mentions::replaceIn($subject, $data);
                if ($erased !== $data) {
                    $this->db->executeStatement(\sprintf('UPDATE %s SET %s = ? WHERE %s = ?', T::LOG, T::DATA, T::ID), [$erased, $id], [Types::JSON, ParameterType::STRING]);
                }
            }
        }

        return new ErasureOutcome(...array_map(
            static fn (string $id): RecordErasure => isset($stored[$id]) ? RecordErasure::erased(self::EVENT, $id) : RecordErasure::deleted(self::EVENT, $id),
            $ids,
        ));
    }

    /**
     * The events that hold one of the ids in one of the columns or in their
     * data. An id is a uuid: nothing in it means anything to LIKE.
     *
     * @param list<string> $columns
     * @param list<string> $ids
     *
     * @return list<FoundRecord>
     */
    private function events(array $columns, array $ids, FoundBy $by): array
    {
        $conditions = [];
        $parameters = [];
        $types = [];
        foreach ($columns as $column) {
            $conditions[] = $column.' IN (?)';
            $parameters[] = $ids;
            $types[] = ArrayParameterType::STRING;
        }
        foreach ($ids as $id) {
            $conditions[] = self::DATA_TEXT.' LIKE ?';
            $parameters[] = '%'.$id.'%';
            $types[] = ParameterType::STRING;
        }

        return $this->found($conditions, $parameters, $types, $by);
    }

    /**
     * @param list<string> $patterns lowercase and escaped
     *
     * @return list<FoundRecord>
     */
    private function mentioning(array $patterns): array
    {
        $conditions = array_map(static fn (): string => \sprintf("%s LIKE ? ESCAPE '%s'", self::DATA_TEXT, Mentions::ESCAPE), $patterns);

        return [] === $conditions ? [] : $this->found($conditions, $patterns, [], FoundBy::Mention);
    }

    /**
     * @param list<string>                           $conditions
     * @param list<mixed>                            $parameters
     * @param list<ArrayParameterType|ParameterType> $types
     *
     * @return list<FoundRecord>
     */
    private function found(array $conditions, array $parameters, array $types, FoundBy $by): array
    {
        $found = [];
        foreach ($this->db->fetchFirstColumn(\sprintf('SELECT %s FROM %s WHERE %s', T::ID, T::LOG, implode(' OR ', $conditions)), $parameters, $types) as $id) {
            $found[] = new FoundRecord(self::EVENT, $this->text($id), $by);
        }

        return $found;
    }

    /**
     * The names and e-mail addresses as JSON writes them, every letter outside
     * ASCII escaped, such as "Nov\u00e1k" for "Novák": the data holds them so.
     *
     * @return list<string>
     */
    private function jsonMentions(DataSubject $subject): array
    {
        $patterns = [];
        foreach ([...$subject->names, ...$subject->emailAddresses] as $term) {
            foreach ([$term, mb_strtolower($term)] as $variant) {
                $json = strtolower(substr(json_encode($variant, \JSON_THROW_ON_ERROR), 1, -1));
                $patterns[] = '%'.strtr($json, [Mentions::ESCAPE => Mentions::ESCAPE.Mentions::ESCAPE, '%' => Mentions::ESCAPE.'%', '_' => Mentions::ESCAPE.'_']).'%';
            }
        }

        return $patterns;
    }

    private function text(mixed $value): string
    {
        return \is_string($value) ? $value : '';
    }
}
