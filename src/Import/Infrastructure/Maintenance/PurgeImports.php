<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Import\Infrastructure\Maintenance;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use Foresi\Import\Application\ImportFiles;
use Foresi\Import\Domain\ImportState;
use Foresi\Instance\Application\Schedule\OperatorTask;
use Psr\Clock\ClockInterface;

/**
 * Deletes the source file, the staged rows and the staged missing records of imports that ended more than
 * 30 days ago. Imports that never ended and were created more than 30 days ago
 * (waiting for the user, not owned by a worker) are cancelled first. The Import
 * record and its counters stay. It works on the whole instance and reads
 * through the connection.
 *
 * The schedule runs it once a day; app:import:purge runs it on demand. A second
 * run at the same moment finds nothing left to do, so the two never conflict.
 */
final readonly class PurgeImports implements OperatorTask
{
    public const string NAME = 'import-purge';
    public const int RETENTION_DAYS = 30;

    public function __construct(
        private Connection $connection,
        private ImportFiles $files,
        private ClockInterface $clock,
    ) {
    }

    public function name(): string
    {
        return self::NAME;
    }

    public function every(): string
    {
        return '1 day';
    }

    public function run(): void
    {
        $this->purge();
    }

    /**
     * @return array{imports: int, cancelled: int, files: int, rows: int}
     */
    public function purge(): array
    {
        $now = $this->clock->now();
        $cutoff = $now->modify(\sprintf('-%d days', self::RETENTION_DAYS));
        $values = static fn (callable $filter): array => array_values(array_map(
            static fn (ImportState $state): string => $state->value,
            array_filter(ImportState::cases(), $filter),
        ));
        $ended = $values(static fn (ImportState $state): bool => $state->isEnd());
        $abandoned = $values(static fn (ImportState $state): bool => $state->isAbandonable());

        /** @var list<array{id: string, file_key: string|null, state: string}> $imports */
        $imports = $this->connection->fetchAllAssociative(
            'SELECT i.id, i.file_key, i.state FROM import i'
            .' WHERE ((i.state IN (?) AND i.finished_at < ?) OR (i.state IN (?) AND i.created_at < ?))'
            .' AND (i.file_key IS NOT NULL OR EXISTS (SELECT 1 FROM import_row r WHERE r.import_id = i.id)'
            .' OR EXISTS (SELECT 1 FROM import_missing_record m WHERE m.import_id = i.id)'
            .' OR EXISTS (SELECT 1 FROM import_ambiguous_match a WHERE a.import_id = i.id))'
            .' ORDER BY i.id',
            [$ended, $cutoff, $abandoned, $cutoff],
            [ArrayParameterType::STRING, Types::DATETIME_IMMUTABLE, ArrayParameterType::STRING, Types::DATETIME_IMMUTABLE],
        );

        $rows = 0;
        $files = 0;
        $cancelled = 0;
        foreach ($imports as $import) {
            $id = $import['id'];
            $cancel = \in_array($import['state'], $abandoned, true);
            // Cancel first, only while the state is still an idle one: the user may have queued the import since the SELECT.
            if ($cancel && 1 !== $this->cancel($id, $abandoned, $now)) {
                continue;
            }
            // The file goes first and deleting is idempotent: a failure below leaves the key in place for the next run.
            if (null !== $import['file_key']) {
                $this->files->delete($import['file_key']);
                ++$files;
            }
            $rows += $this->connection->transactional(function (Connection $connection) use ($id): int {
                $deleted = $connection->executeStatement('DELETE FROM import_row WHERE import_id = ?', [$id]);
                $connection->executeStatement('DELETE FROM import_missing_record WHERE import_id = ?', [$id]);
                $connection->executeStatement('DELETE FROM import_ambiguous_match WHERE import_id = ?', [$id]);
                $connection->executeStatement('UPDATE import SET file_key = NULL WHERE id = ?', [$id]);

                return (int) $deleted;
            });
            $cancelled += $cancel ? 1 : 0;
        }

        return ['imports' => \count($imports), 'cancelled' => $cancelled, 'files' => $files, 'rows' => $rows];
    }

    /**
     * @param list<string> $idleStates
     *
     * @return int the number of imports cancelled: 0 when the state moved on
     */
    private function cancel(string $id, array $idleStates, \DateTimeImmutable $at): int
    {
        return (int) $this->connection->executeStatement(
            'UPDATE import SET state = ?, finished_at = ? WHERE id = ? AND state IN (?)',
            [ImportState::Cancelled->value, $at, $id, $idleStates],
            [Types::STRING, Types::DATETIME_IMMUTABLE, Types::STRING, ArrayParameterType::STRING],
        );
    }
}
