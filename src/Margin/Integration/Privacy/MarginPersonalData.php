<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Margin\Integration\Privacy;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Foresi\Margin\Domain\CostShare;
use Foresi\Margin\Domain\DocumentAllocation;
use Foresi\Margin\Domain\LineAllocation;
use Foresi\Margin\Domain\PlannedAllocation;
use Foresi\Margin\Domain\RebillPairing;
use Foresi\Margin\Domain\SupplierDefault;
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

/**
 * The margins of a client who is a person: the costs assigned to them, the
 * shares they bear, the rebilling to them, and the defaults of a supplier who
 * is one, found by their contact; and the assignments a user made. The
 * margins hold no names or text of their own.
 *
 * Erasure keeps them: the margins of the firm rest on them, and they name the
 * person only by the contact, which Party erases. A value a margin declares
 * personal is erased all the same.
 */
final readonly class MarginPersonalData implements PersonalDataSource
{
    public const string DOCUMENT_ALLOCATION = 'margin_document_allocation';
    public const string LINE_ALLOCATION = 'margin_line_allocation';
    public const string PLANNED_ALLOCATION = 'margin_planned_allocation';
    public const string SUPPLIER_DEFAULT = 'margin_supplier_default';
    public const string REBILL_PAIRING = 'margin_rebill_pairing';
    public const string COST_SHARE = 'margin_cost_share';

    /**
     * Each record kind: its entity and table, the columns that hold a contact
     * id, the JSON column whose shares name one, and the columns that hold a
     * user id.
     *
     * @var array<string, array{class-string, string, list<string>, ?string, list<string>}>
     */
    private const array RECORDS = [
        self::DOCUMENT_ALLOCATION => [DocumentAllocation::class, 'margin_document_allocation', ['recipient'], null, ['updated_by']],
        self::LINE_ALLOCATION => [LineAllocation::class, 'margin_line_allocation', [], 'allocation', ['updated_by']],
        self::PLANNED_ALLOCATION => [PlannedAllocation::class, 'margin_planned_allocation', [], 'allocation', ['created_by']],
        self::SUPPLIER_DEFAULT => [SupplierDefault::class, 'margin_supplier_default', ['supplier_id', 'recipient'], null, []],
        self::REBILL_PAIRING => [RebillPairing::class, 'margin_rebill_pairing', ['customer_id'], null, []],
        self::COST_SHARE => [CostShare::class, 'margin_cost_share', ['recipient'], null, []],
    ];

    public function __construct(
        private EntityManagerInterface $em,
        private RecordValues $values,
        private PersonalValues $personal,
    ) {
    }

    public function find(DataSubject $subject): FoundRecords
    {
        $found = [];
        foreach (self::RECORDS as $record => [, $table, $contactColumns, $json]) {
            $found = [...$found, ...$this->linking($record, $table, $contactColumns, $json, $subject->partyIds, FoundBy::Contact)];
        }
        foreach (self::RECORDS as $record => [, $table, , , $userColumns]) {
            $found = [...$found, ...$this->linking($record, $table, $userColumns, null, $subject->userIds, FoundBy::User)];
        }

        return new FoundRecords(...$found);
    }

    public function export(DataSubject $subject, FoundRecords $found, PersonalDataExport $export): void
    {
        foreach (self::RECORDS as $record => [$class]) {
            $ids = array_map(static fn (FoundRecord $one): string => $one->id, $found->of($record));
            foreach ($this->em->getRepository($class)->findBy(['id' => $ids]) as $entity) {
                $export->record($record, $entity->id(), $this->values->of($entity));
            }
        }
    }

    public function erase(DataSubject $subject, FoundRecords $found, ErasureContext $context): ErasureOutcome
    {
        $entities = [];
        foreach (self::RECORDS as $record => [$class]) {
            $ids = array_map(static fn (FoundRecord $one): string => $one->id, $found->of($record));
            foreach ([] === $ids ? [] : $this->em->getRepository($class)->findBy(['id' => $ids]) as $entity) {
                $entities[$record][$entity->id()] = $entity;
            }
        }
        $outcome = [];
        foreach ($found->all() as $record) {
            $entity = $entities[$record->record][$record->id] ?? null;
            if (null === $entity) {
                $outcome[] = RecordErasure::deleted($record->record, $record->id);
                continue;
            }
            if (FoundBy::Contact === $record->by) {
                $this->personal->erase($entity, $subject);
            } else {
                // An assignment the person made as a user: the firm's work.
                $this->personal->eraseMentions($entity, $subject);
            }
            $outcome[] = RecordErasure::erased($record->record, $record->id);
        }

        return new ErasureOutcome(...$outcome);
    }

    /**
     * The rows of a table that hold one of the ids in one of the columns, or
     * in the shares of the JSON column. An id is a uuid, written lowercase:
     * nothing in it means anything to LIKE.
     *
     * @param list<string> $columns
     * @param list<string> $ids
     *
     * @return list<FoundRecord>
     */
    private function linking(string $record, string $table, array $columns, ?string $json, array $ids, FoundBy $by): array
    {
        $conditions = [];
        $parameters = [];
        $types = [];
        foreach ($columns as $column) {
            $conditions[] = $column.' IN (?)';
            $parameters[] = $ids;
            $types[] = ArrayParameterType::STRING;
        }
        foreach (null === $json ? [] : $ids as $id) {
            $conditions[] = \sprintf('CAST(%s AS TEXT) LIKE ?', $json);
            $parameters[] = '%'.$id.'%';
            $types[] = ParameterType::STRING;
        }
        if ([] === $conditions) {
            return [];
        }
        $found = [];
        foreach ($this->em->getConnection()->fetchFirstColumn(\sprintf('SELECT id FROM %s WHERE %s', $table, implode(' OR ', $conditions)), $parameters, $types) as $id) {
            $found[] = new FoundRecord($record, \is_string($id) ? $id : '', $by);
        }

        return $found;
    }
}
