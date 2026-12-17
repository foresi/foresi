<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\CashFlow\Integration\Privacy;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Foresi\CashFlow\Domain\DocumentPairing;
use Foresi\CashFlow\Domain\PlannedItem;
use Foresi\Privacy\Contract\Mentions;
use Foresi\Privacy\Contract\PersonalValues;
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
 * The cash flow records about a person: the planned items with them as the
 * counterparty or whose name mentions them, and the pairings of documents
 * with them as the counterparty or decided by them. A planned item matches
 * movements by an account too, but Party shares no contact's accounts, so
 * the counterparty and the name are what find it.
 *
 * Erasure keeps the records, as the forecast of the firm needs them, still
 * pointing to the person's contact, which Party erases: a planned item with
 * them as the counterparty loses the account it matches by and the mentions
 * in its name; another record loses the mentions only.
 */
final readonly class CashFlowPersonalData implements PersonalDataSource
{
    public const string PLANNED_ITEM = 'cash_flow_planned_item';
    public const string DOCUMENT_PAIRING = 'cash_flow_document_pairing';

    /** Ids per query at most, well below the parameter limits of the databases. */
    private const int CHUNK = 500;

    public function __construct(
        private EntityManagerInterface $em,
        private RecordValues $values,
        private PersonalValues $personal,
    ) {
    }

    public function find(DataSubject $subject): FoundRecords
    {
        $parties = Id::onlyUuids($subject->partyIds);
        $found = [];
        foreach ($this->ids('SELECT id FROM cash_flow_planned_item WHERE counterparty_id IN (?)', $parties) as $id) {
            $found[] = new FoundRecord(self::PLANNED_ITEM, $id, FoundBy::Contact);
        }
        foreach ($this->ids('SELECT id FROM cash_flow_document_pairing WHERE counterparty_id IN (?)', $parties) as $id) {
            $found[] = new FoundRecord(self::DOCUMENT_PAIRING, $id, FoundBy::Contact);
        }
        foreach ($this->ids('SELECT id FROM cash_flow_document_pairing WHERE decided_by IN (?)', Id::onlyUuids($subject->userIds)) as $id) {
            $found[] = new FoundRecord(self::DOCUMENT_PAIRING, $id, FoundBy::User);
        }
        foreach ($this->mentioning('SELECT id FROM cash_flow_planned_item WHERE %s', ['name'], Mentions::patterns($subject)) as $id) {
            $found[] = new FoundRecord(self::PLANNED_ITEM, $id, FoundBy::Mention);
        }

        return new FoundRecords(...$found);
    }

    public function export(DataSubject $subject, FoundRecords $found, PersonalDataExport $export): void
    {
        foreach ($this->load(PlannedItem::class, $found, self::PLANNED_ITEM) as $item) {
            $export->record(self::PLANNED_ITEM, $item->id(), $this->values->of($item));
        }
        foreach ($this->load(DocumentPairing::class, $found, self::DOCUMENT_PAIRING) as $pairing) {
            $export->record(self::DOCUMENT_PAIRING, $pairing->id(), $this->values->of($pairing));
        }
    }

    public function erase(DataSubject $subject, FoundRecords $found, ErasureContext $context): ErasureOutcome
    {
        $entities = [];
        foreach ($this->load(PlannedItem::class, $found, self::PLANNED_ITEM) as $item) {
            $entities[self::PLANNED_ITEM][$item->id()] = $item;
        }
        foreach ($this->load(DocumentPairing::class, $found, self::DOCUMENT_PAIRING) as $pairing) {
            $entities[self::DOCUMENT_PAIRING][$pairing->id()] = $pairing;
        }
        $outcome = [];
        foreach ($found->all() as $record) {
            $entity = $entities[$record->record][$record->id] ?? null;
            if (null === $entity) {
                $outcome[] = RecordErasure::deleted($record->record, $record->id);
                continue;
            }
            $counterparty = $entity instanceof PlannedItem ? $entity->counterparty()?->id() : $entity->counterpartyId();
            if (null !== $counterparty && \in_array($counterparty, $subject->partyIds, true)) {
                $this->personal->erase($entity, $subject);
            } else {
                // A mention, or the person's decision as a user: the record is the firm's.
                $this->personal->eraseMentions($entity, $subject);
            }
            $outcome[] = RecordErasure::erased($record->record, $record->id);
        }

        return new ErasureOutcome(...$outcome);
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
