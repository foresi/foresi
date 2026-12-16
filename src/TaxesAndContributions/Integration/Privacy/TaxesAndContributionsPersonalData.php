<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\TaxesAndContributions\Integration\Privacy;

use Doctrine\ORM\EntityManagerInterface;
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
use Foresi\Shared\Contract\Privacy\RetainedDocument;
use Foresi\Shared\Contract\Privacy\Retention;
use Foresi\TaxesAndContributions\Application\TaxesAccess;
use Foresi\TaxesAndContributions\Domain\OwnerProfile;
use Foresi\TaxesAndContributions\Domain\StatusPeriod;
use Foresi\TaxesAndContributions\Domain\YearInputs;

/**
 * The owner profile (ADR 0058): the taxes and contributions of the owner of
 * the firm, their inputs of each year, the accounts they pay and their dated
 * statuses. It belongs to whoever owns the firm, so it is found for a user
 * who is an owner now.
 *
 * Erasure keeps it unchanged: it is what the owner's taxes and contributions
 * are counted and paid from, a tax record, kept for the period of the firm's
 * country from the end of what it covers: the last year of the profile's
 * inputs, and the day before the next status of its kind. When that period
 * ends, the inputs of the years are erased and the statuses deleted.
 */
final readonly class TaxesAndContributionsPersonalData implements PersonalDataSource
{
    public const string PROFILE = 'owner_profile';
    public const string STATUS = 'owner_status_period';

    public function __construct(
        private EntityManagerInterface $em,
        private RecordValues $values,
        private TaxesAccess $access,
        private PersonalValues $personal,
        private Retention $retention,
    ) {
    }

    public function find(DataSubject $subject): FoundRecords
    {
        $owner = array_any($subject->userIds, $this->access->isOwnerMember(...));
        $profile = $owner ? $this->em->find(OwnerProfile::class, OwnerProfile::ID) : null;
        if (!$profile instanceof OwnerProfile) {
            return new FoundRecords();
        }

        $found = [new FoundRecord(self::PROFILE, (string) $profile->id(), FoundBy::User)];
        foreach ($this->statuses() as $status) {
            $found[] = new FoundRecord(self::STATUS, $status->id(), FoundBy::User);
        }

        return new FoundRecords(...$found);
    }

    public function export(DataSubject $subject, FoundRecords $found, PersonalDataExport $export): void
    {
        foreach ($found->of(self::PROFILE) as $record) {
            $profile = $this->em->find(OwnerProfile::class, (int) $record->id);
            if ($profile instanceof OwnerProfile) {
                $export->record(self::PROFILE, $record->id, $this->values->of($profile));
            }
        }
        $ids = array_map(static fn (FoundRecord $record): string => $record->id, $found->of(self::STATUS));
        if ([] === $ids) {
            return;
        }
        foreach ($this->em->getRepository(StatusPeriod::class)->findBy(['id' => $ids]) as $status) {
            $export->record(self::STATUS, $status->id(), $this->values->of($status));
        }
    }

    public function erase(DataSubject $subject, FoundRecords $found, ErasureContext $context): ErasureOutcome
    {
        $statuses = [];
        foreach ($this->statuses() as $status) {
            $statuses[$status->id()] = $status;
        }
        $erasures = [];
        foreach ($found->all() as $record) {
            $entity = match ($record->record) {
                self::PROFILE => $this->em->find(OwnerProfile::class, (int) $record->id),
                self::STATUS => $statuses[$record->id] ?? null,
                default => throw new \LogicException(\sprintf('Taxes and contributions keep no record "%s".', $record->record)),
            };
            if (null === $entity) {
                $erasures[] = RecordErasure::deleted($record->record, $record->id);
            } elseif ($context->retentionEnded) {
                $erasures[] = $this->eraseRetained($subject, $record, $entity);
            } else {
                $dated = $entity instanceof OwnerProfile ? $this->profileEnd($entity) : $this->statusEnd($entity, $statuses);
                // A profile without a year, or a status still in force, covers today, the last day known.
                $erasures[] = $this->retention->retained($record->record, $record->id, RetainedDocument::TaxRecord, $dated ?? $context->at);
            }
        }

        return new ErasureOutcome(...$erasures);
    }

    /**
     * The last day of the last year the profile holds inputs of, or null for none.
     */
    private function profileEnd(OwnerProfile $profile): ?\DateTimeImmutable
    {
        $years = array_map(static fn (YearInputs $inputs): int => $inputs->year(), $profile->years());

        return [] === $years ? null : new \DateTimeImmutable(max($years).'-12-31');
    }

    /**
     * The day before the next status of the same kind, or null while none follows.
     *
     * @param array<string, StatusPeriod> $statuses
     */
    private function statusEnd(StatusPeriod $status, array $statuses): ?\DateTimeImmutable
    {
        $next = null;
        foreach ($statuses as $other) {
            if ($other->kind() === $status->kind() && $other->validFrom() > $status->validFrom() && (null === $next || $other->validFrom() < $next)) {
                $next = $other->validFrom();
            }
        }

        return $next?->modify('-1 day');
    }

    /**
     * A record retained until its period ended, erased as a record the firm
     * need not keep: the inputs of the years go, and a status, the owner's
     * own, is deleted.
     */
    private function eraseRetained(DataSubject $subject, FoundRecord $record, OwnerProfile|StatusPeriod $entity): RecordErasure
    {
        if ($entity instanceof StatusPeriod) {
            $this->em->remove($entity);

            return RecordErasure::deleted($record->record, $record->id);
        }
        $this->personal->erase($entity, $subject);

        return RecordErasure::erased($record->record, $record->id);
    }

    /**
     * @return list<StatusPeriod>
     */
    private function statuses(): array
    {
        return $this->em->getRepository(StatusPeriod::class)->findAll();
    }
}
