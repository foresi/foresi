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
use Foresi\Shared\Contract\Privacy\PersonalData;
use Foresi\Shared\Contract\Privacy\PersonalDataExport;
use Foresi\Shared\Contract\Privacy\PersonalDataSource;
use Foresi\Shared\Contract\Privacy\RecordErasure;
use Foresi\Shared\Contract\Privacy\RetainedDocument;
use Foresi\Shared\Contract\Privacy\Retention;
use Foresi\Vat\Domain\PaymentAssignment;
use Foresi\Vat\Domain\PeriodEntry;

/**
 * The VAT records about a person (ADR 0058): the periods their user marked
 * settled, the tax payments their user assigned, and the notes of settled
 * periods that mention them. VAT keeps no record of a contact: its periods
 * are counted from the documents of other modules.
 *
 * Erasure keeps them all unchanged: a settled period and its payment are tax
 * records, kept for the period of the firm's country from the last day of
 * the VAT period, or, for a payment assigned to no period, from the day it
 * was assigned. When that period ends, the note of a settled period becomes
 * PersonalData::ERASED; the amounts, the days and the user who settled or
 * assigned, whom Identity keeps as a former user, stay.
 */
final readonly class VatPersonalData implements PersonalDataSource
{
    public const string PERIOD = 'vat_period_entry';
    public const string PAYMENT_ASSIGNMENT = 'vat_payment_assignment';

    private const int BATCH = 500;

    public function __construct(
        private EntityManagerInterface $em,
        private RecordValues $values,
        private Retention $retention,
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
        $erasures = [];
        foreach ($found->all() as $record) {
            $entity = match ($record->record) {
                self::PERIOD => $this->em->find(PeriodEntry::class, $record->id),
                self::PAYMENT_ASSIGNMENT => $this->em->find(PaymentAssignment::class, $record->id),
                default => throw new \LogicException(\sprintf('VAT keeps no record "%s".', $record->record)),
            };
            if (null === $entity) {
                $erasures[] = RecordErasure::deleted($record->record, $record->id);
            } elseif ($context->retentionEnded) {
                $erasures[] = $this->eraseRetained($record, $entity);
            } else {
                $dated = self::periodEnd($entity->periodKey()) ?? ($entity instanceof PaymentAssignment ? $entity->assignedAt() : null);
                $erasures[] = $this->retention->retained($record->record, $record->id, RetainedDocument::TaxRecord, $dated);
            }
        }

        return new ErasureOutcome(...$erasures);
    }

    /**
     * The last day of the VAT period of a key, a month ("2026-11") or a
     * quarter ("2026-Q4"), or null for no period.
     */
    private static function periodEnd(?string $key): ?\DateTimeImmutable
    {
        if (null !== $key && 1 === preg_match('/^(\d{4})-Q([1-4])$/D', $key, $quarter)) {
            $key = \sprintf('%s-%02d', $quarter[1], 3 * (int) $quarter[2]);
        }
        $month = null === $key ? false : \DateTimeImmutable::createFromFormat('!Y-m', $key);

        return false === $month ? null : $month->modify('last day of this month');
    }

    /**
     * A record retained until its period ended, erased as a record the firm
     * need not keep. The person's names are erased by now, so the note of a
     * settled period, which may name them, is replaced whole; an assigned
     * payment holds nothing of theirs but the user.
     */
    private function eraseRetained(FoundRecord $record, PeriodEntry|PaymentAssignment $entity): RecordErasure
    {
        if ($entity instanceof PeriodEntry && null !== $entity->settledNote()) {
            $this->em->getClassMetadata(PeriodEntry::class)->setFieldValue($entity, 'settledNote', PersonalData::ERASED);
        }

        return RecordErasure::erased($record->record, $record->id);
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
