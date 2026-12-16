<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\DocumentTemplates\Infrastructure\Doctrine;

use Doctrine\ORM\EntityManagerInterface;
use Foresi\DocumentTemplates\Application\DocumentQueries;
use Foresi\DocumentTemplates\Application\View\DocumentLists;
use Foresi\DocumentTemplates\Domain\Document;
use Foresi\Instance\Application\InstanceClock;
use Foresi\Shared\Application\View\Condition;
use Foresi\Shared\Application\View\ViewFilter;
use Foresi\Shared\Infrastructure\View\DqlConditions;

/**
 * Compiles the filter of the documents' list (DqlConditions): the trash is the one field without
 * a column.
 */
final readonly class DoctrineDocumentQueries implements DocumentQueries
{
    private const array COLUMNS = [
        DocumentLists::TITLE => 'd.title',
        DocumentLists::TYPE => 'd.typeId',
        DocumentLists::STATUS => 'd.status',
        DocumentLists::CREATED => 'd.createdAt',
    ];

    public function __construct(private EntityManagerInterface $em, private DocumentLists $lists, private InstanceClock $clock)
    {
    }

    public function index(ViewFilter $filter, string $text, int $limit): array
    {
        $trashed = static fn (Condition $condition): array => [DqlConditions::derivedBoolean($condition, 'd.trashedAt IS NOT NULL'), []];
        [$condition, $parameters] = new DqlConditions($this->lists->list(), self::COLUMNS, $trashed)->compile($filter, $this->clock->today(...), 'v');
        $query = $this->em->createQueryBuilder()->select('d')->from(Document::class, 'd')
            ->where($condition)
            ->orderBy('d.createdAt', \SortDirection::Descending)->addOrderBy('d.id', \SortDirection::Descending)
            ->setMaxResults($limit);
        if ([] === $filter->on(DocumentLists::TRASHED)) {
            $query->andWhere('d.trashedAt IS NULL');
        }
        if ('' !== $text) {
            $query->andWhere("LOWER(d.title) LIKE :text ESCAPE '!'")
                ->setParameter('text', '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($text)).'%');
        }
        foreach ($parameters as $name => [$value, $type]) {
            $query->setParameter($name, $value, $type);
        }

        /* @var list<Document> */
        return $query->getQuery()->getResult();
    }
}
