<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tags\Integration\Privacy;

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
use Foresi\Tags\Domain\Tag;
use Foresi\Tags\Domain\TagLink;

/**
 * The tags on the person's contacts, and the tags and tag links the person's
 * users created or put in the trash. A link is exported with its tag's name,
 * which its values only name by id.
 *
 * Erasure deletes the tags on the person's contacts: what the firm noted about
 * them. The tags and links the person's users made are the firm's and stay.
 */
final readonly class TagsPersonalData implements PersonalDataSource
{
    public const string TAG = 'tag';
    public const string LINK = 'tag_link';

    /** The record kind of a contact, as the Contacts module tags it. */
    private const string CONTACT_KIND = 'contact';

    public function __construct(
        private EntityManagerInterface $em,
        private RecordValues $values,
        private PersonalValues $personal,
    ) {
    }

    public function find(DataSubject $subject): FoundRecords
    {
        $found = [];
        if ([] !== $subject->partyIds) {
            foreach ($this->ids(TagLink::class, 'e.kind = :kind AND e.recordId IN (:ids)', ['kind' => self::CONTACT_KIND, 'ids' => $subject->partyIds]) as $id) {
                $found[] = new FoundRecord(self::LINK, $id, FoundBy::Contact);
            }
        }
        if ([] !== $subject->userIds) {
            foreach ($this->ids(TagLink::class, 'e.createdBy IN (:users)', ['users' => $subject->userIds]) as $id) {
                $found[] = new FoundRecord(self::LINK, $id, FoundBy::User);
            }
            foreach ($this->ids(Tag::class, 'e.createdBy IN (:users) OR e.deletedBy IN (:users)', ['users' => $subject->userIds]) as $id) {
                $found[] = new FoundRecord(self::TAG, $id, FoundBy::User);
            }
        }

        return new FoundRecords(...$found);
    }

    public function export(DataSubject $subject, FoundRecords $found, PersonalDataExport $export): void
    {
        $tagIds = $this->idsOf($found, self::TAG);
        if ([] !== $tagIds) {
            foreach ($this->em->getRepository(Tag::class)->findBy(['id' => $tagIds], ['id' => 'ASC']) as $tag) {
                $export->record(self::TAG, $tag->id(), $this->values->of($tag));
            }
        }
        $linkIds = $this->idsOf($found, self::LINK);
        if ([] === $linkIds) {
            return;
        }
        /** @var list<TagLink> $links */
        $links = $this->em->createQuery('SELECT l, t FROM '.TagLink::class.' l JOIN l.tag t WHERE l.id IN (:ids) ORDER BY l.id')
            ->setParameter('ids', $linkIds)
            ->getResult();
        foreach ($links as $link) {
            $export->record(self::LINK, $link->id(), [...$this->values->of($link), 'tag_name' => $link->tag()->name()]);
        }
    }

    public function erase(DataSubject $subject, FoundRecords $found, ErasureContext $context): ErasureOutcome
    {
        $entities = [];
        foreach ([self::TAG => Tag::class, self::LINK => TagLink::class] as $record => $class) {
            $ids = $this->idsOf($found, $record);
            foreach ([] === $ids ? [] : $this->em->getRepository($class)->findBy(['id' => $ids]) as $entity) {
                $entities[$record][$entity->id()] = $entity;
            }
        }
        $outcome = [];
        foreach ($found->all() as $record) {
            $entity = $entities[$record->record][$record->id] ?? null;
            if (null === $entity) {
                $outcome[] = RecordErasure::deleted($record->record, $record->id);
            } elseif ($entity instanceof TagLink && self::CONTACT_KIND === $entity->kind() && \in_array($entity->recordId(), $subject->partyIds, true)) {
                $this->em->remove($entity);
                $outcome[] = RecordErasure::deleted($record->record, $record->id);
            } else {
                // The person's work as a user: it stays with the firm.
                $this->personal->eraseMentions($entity, $subject);
                $outcome[] = RecordErasure::erased($record->record, $record->id);
            }
        }

        return new ErasureOutcome(...$outcome);
    }

    /**
     * @param class-string         $class
     * @param array<string, mixed> $parameters
     *
     * @return list<string>
     */
    private function ids(string $class, string $condition, array $parameters): array
    {
        /** @var list<string> $ids */
        $ids = $this->em->createQuery('SELECT e.id FROM '.$class.' e WHERE '.$condition.' ORDER BY e.id')
            ->setParameters($parameters)
            ->getSingleColumnResult();

        return $ids;
    }

    /**
     * @return list<string>
     */
    private function idsOf(FoundRecords $found, string $record): array
    {
        return array_map(static fn (FoundRecord $one): string => $one->id, $found->of($record));
    }
}
