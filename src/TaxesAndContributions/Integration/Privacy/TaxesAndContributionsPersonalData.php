<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\TaxesAndContributions\Integration\Privacy;

use Doctrine\ORM\EntityManagerInterface;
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
use Foresi\TaxesAndContributions\Application\TaxesAccess;
use Foresi\TaxesAndContributions\Domain\OwnerProfile;
use Foresi\TaxesAndContributions\Domain\StatusPeriod;

/**
 * The owner profile (ADR 0058): the taxes and contributions of the owner of
 * the firm, their inputs of each year, the accounts they pay and their dated
 * statuses. It belongs to whoever owns the firm, so it is found for a user
 * who is an owner now.
 *
 * Erasure keeps it unchanged: it is what the owner's taxes and contributions
 * are counted and paid from, a tax record.
 */
final readonly class TaxesAndContributionsPersonalData implements PersonalDataSource
{
    public const string PROFILE = 'owner_profile';
    public const string STATUS = 'owner_status_period';

    /** What keeps the owner profile and its statuses unchanged. */
    private const string LEGAL_BASIS = 'Accounting and tax records (VAT Act § 35(2), Accounting Act § 31(2))';

    public function __construct(
        private EntityManagerInterface $em,
        private RecordValues $values,
        private TaxesAccess $access,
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
        return new ErasureOutcome(...array_map(
            static fn (FoundRecord $record): RecordErasure => RecordErasure::retained($record->record, $record->id, self::LEGAL_BASIS, null),
            $found->all(),
        ));
    }

    /**
     * @return list<StatusPeriod>
     */
    private function statuses(): array
    {
        return $this->em->getRepository(StatusPeriod::class)->findAll();
    }
}
