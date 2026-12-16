<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Vat\Integration\Privacy;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;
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
use Foresi\Vat\Domain\PaymentAssignment;
use Foresi\Vat\Domain\PeriodEntry;

/**
 * The VAT records about a person (ADR 0058): the periods their user marked
 * settled, the tax payments their user assigned, and the notes of settled
 * periods that mention them. VAT keeps no record of a contact: its periods
 * are counted from the documents of other modules.
 *
 * Erasure keeps them all unchanged: a settled period and its payment are tax
 * records.
 */
final readonly class VatPersonalData implements PersonalDataSource
{
    public const string PERIOD = 'vat_period_entry';
    public const string PAYMENT_ASSIGNMENT = 'vat_payment_assignment';

    /** What keeps the periods and the payments assigned to them unchanged. */
    private const string LEGAL_BASIS = 'Accounting and tax records (VAT Act § 35(2), Accounting Act § 31(2))';

    private const int BATCH = 500;

    public function __construct(
        private EntityManagerInterface $em,
        private RecordValues $values,
    ) {
    }

    public function find(DataSubject $subject): FoundRecords
    {
        $found = [];
        if ([] !== $subject->userIds) {
            foreach ($this->column('SELECT period_key FROM vat_period_entry WHERE settled_by IN (:users)', $subject->userIds) as $key) {
                $found[] = new FoundRecord(self::PERIOD, $key, FoundBy::User);
            }
            foreach ($this->column('SELECT movement_id FROM vat_payment_assignment WHERE assigned_by IN (:users)', $subject->userIds) as $movement) {
                $found[] = new FoundRecord(self::PAYMENT_ASSIGNMENT, $movement, FoundBy::User);
            }
        }
        foreach (Mentions::patterns($subject) as $pattern) {
            $keys = $this->em->getConnection()->fetchFirstColumn("SELECT period_key FROM vat_period_entry WHERE LOWER(settled_note) LIKE :pattern ESCAPE '".Mentions::ESCAPE."'", ['pattern' => $pattern]);
            foreach ($this->strings($keys) as $key) {
                $found[] = new FoundRecord(self::PERIOD, $key, FoundBy::Mention);
            }
        }

        return new FoundRecords(...$found);
    }

    public function export(DataSubject $subject, FoundRecords $found, PersonalDataExport $export): void
    {
        foreach ([self::PERIOD => [PeriodEntry::class, 'periodKey'], self::PAYMENT_ASSIGNMENT => [PaymentAssignment::class, 'movementId']] as $kind => [$class, $key]) {
            $ids = array_map(static fn (FoundRecord $record): string => $record->id, $found->of($kind));
            foreach (array_chunk($ids, self::BATCH) as $batch) {
                foreach ($this->em->getRepository($class)->findBy([$key => $batch]) as $entity) {
                    $export->record($kind, $entity instanceof PeriodEntry ? $entity->periodKey() : $entity->movementId(), $this->values->of($entity));
                }
            }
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
     * @param list<string> $users
     *
     * @return list<string>
     */
    private function column(string $sql, array $users): array
    {
        return $this->strings($this->em->getConnection()->fetchFirstColumn($sql, ['users' => $users], ['users' => ArrayParameterType::STRING]));
    }

    /**
     * @param list<mixed> $values
     *
     * @return list<string>
     */
    private function strings(array $values): array
    {
        return array_values(array_filter($values, \is_string(...)));
    }
}
