<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Calendar\Integration\Privacy;

use Doctrine\ORM\EntityManagerInterface;
use Foresi\Calendar\Domain\CalendarFeed;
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
 * The calendar feeds of the person's users, revoked ones too. The hash of a
 * feed's token is not exported: the history leaves it out as well.
 *
 * Erasure deletes the feeds: each is the person's own link to their calendar,
 * and no link of an erased person may still open it.
 */
final readonly class CalendarPersonalData implements PersonalDataSource
{
    public const string FEED = 'calendar_feed';

    public function __construct(
        private EntityManagerInterface $em,
        private RecordValues $values,
    ) {
    }

    public function find(DataSubject $subject): FoundRecords
    {
        if ([] === $subject->userIds) {
            return new FoundRecords();
        }
        /** @var list<string> $ids */
        $ids = $this->em->createQuery('SELECT f.id FROM '.CalendarFeed::class.' f WHERE f.userId IN (:users) ORDER BY f.id')
            ->setParameter('users', $subject->userIds)
            ->getSingleColumnResult();

        return new FoundRecords(...array_map(static fn (string $id): FoundRecord => new FoundRecord(self::FEED, $id, FoundBy::User), $ids));
    }

    public function export(DataSubject $subject, FoundRecords $found, PersonalDataExport $export): void
    {
        $ids = array_map(static fn (FoundRecord $one): string => $one->id, $found->of(self::FEED));
        if ([] === $ids) {
            return;
        }
        foreach ($this->em->getRepository(CalendarFeed::class)->findBy(['id' => $ids], ['id' => 'ASC']) as $feed) {
            $export->record(self::FEED, $feed->id(), $this->values->of($feed));
        }
    }

    public function erase(DataSubject $subject, FoundRecords $found, ErasureContext $context): ErasureOutcome
    {
        $ids = array_map(static fn (FoundRecord $one): string => $one->id, $found->of(self::FEED));
        foreach ([] === $ids ? [] : $this->em->getRepository(CalendarFeed::class)->findBy(['id' => $ids]) as $feed) {
            $this->em->remove($feed);
        }

        return new ErasureOutcome(...array_map(static fn (FoundRecord $one): RecordErasure => RecordErasure::deleted($one->record, $one->id), $found->all()));
    }
}
