<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tags\Infrastructure\Doctrine;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Foresi\Tags\Application\TagsStore;
use Foresi\Tags\Domain\Tag;
use Foresi\Tags\Domain\TagLink;

final readonly class DoctrineTagsStore implements TagsStore
{
    public function __construct(private EntityManagerInterface $em)
    {
    }

    public function live(string $id): ?Tag
    {
        return $this->em->getRepository(Tag::class)->findOneBy(['id' => $id, 'deletedAt' => null]);
    }

    public function any(string $id): ?Tag
    {
        return $this->em->getRepository(Tag::class)->find($id);
    }

    /**
     * Compared in PHP: LOWER of SQLite folds ASCII letters only, and a firm has few tags.
     */
    public function named(string $name): ?Tag
    {
        $wanted = mb_strtolower(trim($name));
        foreach ($this->all() as $tag) {
            if (mb_strtolower($tag->name()) === $wanted) {
                return $tag;
            }
        }

        return null;
    }

    public function all(): array
    {
        return $this->em->getRepository(Tag::class)->findBy(['deletedAt' => null], ['name' => 'ASC', 'id' => 'ASC']);
    }

    public function inTrash(): array
    {
        /* @var list<Tag> */
        return $this->em
            ->createQuery('SELECT t FROM '.Tag::class.' t WHERE t.deletedAt IS NOT NULL ORDER BY t.deletedAt DESC, t.id DESC')
            ->getResult();
    }

    public function trashedBefore(\DateTimeImmutable $moment): array
    {
        /* @var list<Tag> */
        return $this->em
            ->createQuery('SELECT t FROM '.Tag::class.' t WHERE t.deletedAt < :moment ORDER BY t.deletedAt ASC, t.id ASC')
            ->setParameter('moment', $moment, Types::DATETIME_IMMUTABLE)
            ->getResult();
    }

    public function linksOfTag(Tag $tag): array
    {
        return $this->em->getRepository(TagLink::class)->findBy(['tag' => $tag], ['kind' => 'ASC', 'recordId' => 'ASC']);
    }

    public function linksOfRecord(string $kind, string $recordId): array
    {
        /* @var list<TagLink> */
        return $this->em
            ->createQuery('SELECT l, t FROM '.TagLink::class.' l JOIN l.tag t WHERE l.kind = :kind AND l.recordId = :record ORDER BY l.id')
            ->setParameter('kind', $kind)
            ->setParameter('record', $recordId)
            ->getResult();
    }

    public function liveLinksOfRecords(string $kind, array $recordIds): array
    {
        /* @var list<TagLink> */
        return $this->em
            ->createQuery('SELECT l, t FROM '.TagLink::class.' l JOIN l.tag t WHERE l.kind = :kind AND l.recordId IN (:records) AND t.deletedAt IS NULL ORDER BY t.name ASC, t.id ASC')
            ->setParameter('kind', $kind)
            ->setParameter('records', $recordIds, ArrayParameterType::STRING)
            ->getResult();
    }

    public function usage(): array
    {
        /** @var list<array{tag: string, kind: string, records: int|string}> $rows */
        $rows = $this->em
            ->createQuery('SELECT IDENTITY(l.tag) AS tag, l.kind AS kind, COUNT(l.id) AS records FROM '.TagLink::class.' l GROUP BY l.tag, l.kind ORDER BY l.kind')
            ->getArrayResult();
        $usage = [];
        foreach ($rows as $row) {
            $usage[$row['tag']][$row['kind']] = (int) $row['records'];
        }

        return $usage;
    }

    public function add(Tag|TagLink $entity): void
    {
        $this->em->persist($entity);
    }

    public function remove(Tag|TagLink $entity): void
    {
        $this->em->remove($entity);
    }
}
