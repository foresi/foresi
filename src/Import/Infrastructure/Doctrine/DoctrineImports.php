<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Import\Infrastructure\Doctrine;

use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use Doctrine\Persistence\ManagerRegistry;
use Foresi\Import\Application\Imports;
use Foresi\Import\Contract\RowOutcome;
use Foresi\Import\Domain\Import;
use Foresi\Import\Domain\ImportAmbiguousMatch;
use Foresi\Import\Domain\ImportMissingRecord;
use Foresi\Import\Domain\ImportRow;
use Foresi\Import\Domain\ImportState;
use Foresi\Import\Domain\Text;

/**
 * Reads and writes imports through the entity manager; bulk statements name
 * the import.
 */
final readonly class DoctrineImports implements Imports
{
    public function __construct(
        private EntityManagerInterface $em,
        private ManagerRegistry $registry,
    ) {
    }

    public function add(Import $import): void
    {
        $this->em->persist($import);
        $this->em->flush();
    }

    public function save(): void
    {
        $this->em->flush();
    }

    public function find(string $id): ?Import
    {
        return $this->em->find(Import::class, $id);
    }

    public function findLocked(string $id): ?Import
    {
        $import = $this->em->find(Import::class, $id);
        if (!$import instanceof Import) {
            return null;
        }
        // An import already in the identity map keeps its stale counters on find(), even with a lock; refresh reads them under the lock.
        $this->em->refresh($import, LockMode::PESSIMISTIC_WRITE);

        return $import;
    }

    public function addRows(array $rows): void
    {
        foreach ($rows as $row) {
            $this->em->persist($row);
        }
        $this->em->flush();
    }

    public function rowsOfChunk(Import $import, int $chunk): array
    {
        return $this->em->getRepository(ImportRow::class)->findBy(['import' => $import, 'chunk' => $chunk], ['rowNumber' => 'ASC']);
    }

    public function transactional(callable $work): mixed
    {
        $connection = $this->em->getConnection();
        $connection->beginTransaction();
        try {
            $result = $work();
            $this->em->flush();
            $connection->commit();

            return $result;
        } catch (\Throwable $failure) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            // A failed flush closes the manager; the caller must be able to query on.
            if (!$this->em->isOpen()) {
                $this->registry->resetManager();
            }
            $this->em->clear();

            throw $failure;
        }
    }

    public function findFresh(string $id): ?Import
    {
        $import = $this->em->find(Import::class, $id);
        if ($import instanceof Import) {
            $this->em->refresh($import);
        }

        return $import;
    }

    public function lockRowsOfChunk(Import $import, int $chunk): array
    {
        return $this->locked(ImportRow::class, $import, $chunk, 'r.rowNumber');
    }

    public function lockMissingOfChunk(Import $import, int $chunk): array
    {
        return $this->locked(ImportMissingRecord::class, $import, $chunk, 'r.id');
    }

    public function hasMissingChunk(Import $import, int $chunk): bool
    {
        return null !== $this->em->getRepository(ImportMissingRecord::class)->findOneBy(['import' => $import, 'chunk' => $chunk]);
    }

    public function resetCheck(Import $import): void
    {
        $this->em->createQueryBuilder()
            ->update(ImportRow::class, 'r')
            ->set('r.outcome', ':none')
            ->set('r.errors', ':empty')
            ->set('r.recordId', ':none')
            ->set('r.matchValue', ':none')
            ->where('r.import = :import')
            ->setParameter('none', null)
            ->setParameter('empty', '[]')
            ->setParameter('import', $import)
            ->getQuery()
            ->execute();
        $this->deleteMissing($import);
        // The bulk update bypassed the loaded rows; let them go so the next read sees the database.
        foreach ($this->em->getUnitOfWork()->getIdentityMap()[ImportRow::class] ?? [] as $row) {
            $this->em->detach($row);
        }
    }

    public function deleteRows(Import $import): void
    {
        $this->em->createQueryBuilder()->delete(ImportRow::class, 'r')->where('r.import = :import')->setParameter('import', $import)->getQuery()->execute();
        $this->deleteMissing($import);
    }

    public function outcomeCounts(Import $import): array
    {
        /** @var list<array{outcome: RowOutcome|string|null, rows: int|string}> $result */
        $result = $this->em->createQueryBuilder()
            ->select('r.outcome AS outcome, COUNT(r.id) AS rows')
            ->from(ImportRow::class, 'r')
            ->where('r.import = :import')
            ->andWhere('r.outcome IS NOT NULL')
            ->groupBy('r.outcome')
            ->setParameter('import', $import)
            ->getQuery()
            ->getArrayResult();

        $counts = [];
        foreach ($result as $line) {
            $outcome = $line['outcome'] instanceof RowOutcome ? $line['outcome']->value : (string) $line['outcome'];
            $counts[$outcome] = (int) $line['rows'];
        }

        return $counts;
    }

    public function isBusy(string $targetKey, ?string $exceptImportId = null): bool
    {
        $query = $this->em->createQueryBuilder()
            ->select('COUNT(i.id)')
            ->from(Import::class, 'i')
            ->where('i.targetKey = :target')
            ->andWhere('i.state IN (:states)')
            ->setParameter('target', $targetKey)
            ->setParameter('states', [ImportState::Running->value, ImportState::Undoing->value]);
        if (null !== $exceptImportId) {
            $query->andWhere('i.id <> :except')->setParameter('except', $exceptImportId);
        }

        return (int) $query->getQuery()->getSingleScalarResult() > 0;
    }

    public function oldestQueued(string $targetKey): ?Import
    {
        return $this->em->getRepository(Import::class)->findOneBy(['targetKey' => $targetKey, 'state' => ImportState::Queued], ['id' => 'ASC']);
    }

    public function rowsWithOutcome(Import $import, RowOutcome $outcome): iterable
    {
        for ($chunk = 0; $chunk < $import->chunks(); ++$chunk) {
            $rows = $this->em->getRepository(ImportRow::class)->findBy(['import' => $import, 'chunk' => $chunk, 'outcome' => $outcome], ['rowNumber' => 'ASC']);
            foreach ($rows as $row) {
                yield $row;
                // Streamed: the rows read are let go, so memory stays flat on a large source.
                $this->em->detach($row);
            }
        }
    }

    public function addAmbiguousMatches(Import $import, array $recordIds): void
    {
        // The import the caller holds may be detached by now (RowSavepoint detaches after every row).
        $managed = $this->em->getReference(Import::class, $import->id()) ?? throw new \LogicException('The import is gone.');
        foreach (array_unique($recordIds) as $recordId) {
            $this->em->persist(new ImportAmbiguousMatch($managed, $recordId));
        }
    }

    public function findRow(string $id): ?ImportRow
    {
        return $this->em->find(ImportRow::class, $id);
    }

    public function findMissingRecord(string $id): ?ImportMissingRecord
    {
        return $this->em->find(ImportMissingRecord::class, $id);
    }

    public function recordsInSource(Import $import, array $recordIds): array
    {
        if ([] === $recordIds) {
            return [];
        }
        /** @var list<string> $found */
        $found = $this->em->createQueryBuilder()
            ->select('DISTINCT r.recordId')
            ->from(ImportRow::class, 'r')
            ->where('r.import = :import')
            ->andWhere('r.recordId IN (:ids)')
            ->setParameter('import', $import)
            ->setParameter('ids', $recordIds)
            ->getQuery()
            ->getSingleColumnResult();

        /** @var list<string> $ambiguous */
        $ambiguous = $this->em->createQueryBuilder()
            ->select('DISTINCT m.recordId')
            ->from(ImportAmbiguousMatch::class, 'm')
            ->where('m.import = :import')
            ->andWhere('m.recordId IN (:ids)')
            ->setParameter('import', $import)
            ->setParameter('ids', $recordIds)
            ->getQuery()
            ->getSingleColumnResult();

        return array_values(array_unique([...$found, ...$ambiguous]));
    }

    public function history(int $limit): array
    {
        return $this->em->getRepository(Import::class)->findBy([], ['createdAt' => 'DESC', 'id' => 'DESC'], $limit);
    }

    public function endedUnseen(string $actorUserId, int $limit): array
    {
        $ended = array_values(array_filter(ImportState::cases(), static fn (ImportState $state): bool => $state->isEnd()));

        /** @var list<Import> $imports */
        $imports = $this->em->createQueryBuilder()
            ->select('i')
            ->from(Import::class, 'i')
            ->where('i.actorUserId = :actor')
            ->andWhere('i.state IN (:states)')
            ->andWhere('i.seenAt IS NULL')
            ->orderBy('i.finishedAt', \SortDirection::Descending)
            ->addOrderBy('i.id', \SortDirection::Descending)
            ->setParameter('actor', $actorUserId)
            ->setParameter('states', array_map(static fn (ImportState $state): string => $state->value, $ended))
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();

        return $imports;
    }

    public function firstRows(Import $import, int $limit): array
    {
        return $this->em->getRepository(ImportRow::class)->findBy(['import' => $import], ['rowNumber' => 'ASC'], $limit);
    }

    public function previewRows(Import $import, RowOutcome $outcome, int $limit, string $text = ''): array
    {
        if ('' !== $text) {
            return $this->rowsWith($import, $outcome, $limit, $text);
        }

        return $this->em->getRepository(ImportRow::class)->findBy(['import' => $import, 'outcome' => $outcome], ['rowNumber' => 'ASC'], $limit);
    }

    /**
     * Only the raw cells are read, row by row, until enough rows hold the text, so a large source
     * never sits in memory as entities.
     *
     * @return list<ImportRow>
     */
    private function rowsWith(Import $import, RowOutcome $outcome, int $limit, string $text): array
    {
        $result = $this->em->getConnection()->executeQuery(
            'SELECT row_number, raw FROM import_row WHERE import_id = :import AND outcome = :outcome ORDER BY row_number',
            ['import' => $import->id(), 'outcome' => $outcome->value],
        );
        $numbers = [];
        foreach ($result->iterateKeyValue() as $number => $raw) {
            $cells = json_decode(\is_string($raw) ? $raw : '[]', true);
            if (false !== mb_stripos(implode(' ', array_filter(\is_array($cells) ? $cells : [], \is_string(...))), $text)) {
                $numbers[] = $number;
                if (\count($numbers) === $limit) {
                    break;
                }
            }
        }
        $result->free();

        return $this->em->getRepository(ImportRow::class)->findBy(['import' => $import, 'rowNumber' => $numbers], ['rowNumber' => 'ASC']);
    }

    public function distinctValues(Import $import, array $columns, int $limit): array
    {
        $counts = array_fill_keys($columns, []);
        if ([] === $columns) {
            return [];
        }
        // Only the raw cells are read, row by row, so a large source never sits in memory as entities.
        $result = $this->em->getConnection()->executeQuery(
            'SELECT raw FROM import_row WHERE import_id = :import',
            ['import' => $import->id()],
        );
        foreach ($result->iterateColumn() as $raw) {
            $cells = json_decode(\is_string($raw) ? $raw : '[]', true);
            if (!\is_array($cells)) {
                continue;
            }
            foreach ($columns as $column) {
                $cell = $cells[$column] ?? '';
                $text = Text::clean(\is_string($cell) ? $cell : '');
                if ('' !== $text) {
                    $counts[$column][$text] = ($counts[$column][$text] ?? 0) + 1;
                }
            }
        }

        $values = [];
        foreach ($counts as $column => $texts) {
            uksort($texts, static fn (string $a, string $b): int => [$texts[$b], $a] <=> [$texts[$a], $b]);
            $values[$column] = ['values' => \array_slice($texts, 0, $limit, true), 'distinct' => \count($texts)];
        }

        return $values;
    }

    /**
     * @template T of ImportRow|ImportMissingRecord
     *
     * @param class-string<T> $class
     *
     * @return list<T>
     */
    private function locked(string $class, Import $import, int $chunk, string $order): array
    {
        $result = $this->em->createQueryBuilder()
            ->select('r')
            ->from($class, 'r')
            ->where('r.import = :import')
            ->andWhere('r.chunk = :chunk')
            ->orderBy($order)
            ->setParameter('import', $import)
            ->setParameter('chunk', $chunk)
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->setHint(Query::HINT_REFRESH, true)
            ->getResult();

        return array_values(array_filter(\is_array($result) ? $result : [], static fn (mixed $entity): bool => $entity instanceof $class));
    }

    private function deleteMissing(Import $import): void
    {
        $this->em->createQueryBuilder()->delete(ImportAmbiguousMatch::class, 'a')->where('a.import = :import')->setParameter('import', $import)->getQuery()->execute();
        $this->em->createQueryBuilder()->delete(ImportMissingRecord::class, 'm')->where('m.import = :import')->setParameter('import', $import)->getQuery()->execute();
    }
}
