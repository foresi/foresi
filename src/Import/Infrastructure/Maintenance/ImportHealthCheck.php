<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Import\Infrastructure\Maintenance;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use Foresi\Import\Application\ImportGate;
use Foresi\Import\Application\Imports;
use Foresi\Import\Domain\Import;
use Foresi\Import\Domain\ImportState;
use Foresi\Instance\Application\Schedule\OperatorTask;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Fails imports that stopped moving. A worker that died for good leaves its import
 * in Reading, Checking, Running or Undoing, and a Running or Undoing one keeps the
 * target away from the imports queued behind it. An import that has changed
 * neither state nor counters for STALL_SECONDS is marked Failed with
 * "import.failure.stalled". Then every target that has queued imports and none
 * running gets its release, which starts the oldest queued one. Failing and
 * releasing are separate steps, so a release that failed is repaired by the next run.
 *
 * It does not re-send lost chunk messages: the Doctrine transport has no reliable
 * way to tell which chunks of one import are still waiting, and a run is not
 * safe to guess at. The import fails and can be uploaded again.
 *
 * It works on the whole instance and finds the imports through the connection.
 * The schedule runs it every 15 minutes; app:import:health runs it on demand.
 * An import or a target that could not be handled is logged, and the next run
 * tries it again.
 */
final readonly class ImportHealthCheck implements OperatorTask
{
    public const string NAME = 'import-health';

    /** Twice the redeliver_timeout of the async transport (7200 s): a message still being handled is redelivered after one. */
    public const int STALL_SECONDS = 14400;

    private const array WORKING = [ImportState::Reading, ImportState::Checking, ImportState::Running, ImportState::Undoing];

    public function __construct(
        private Connection $connection,
        private Imports $imports,
        private ImportGate $gate,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    public function name(): string
    {
        return self::NAME;
    }

    public function every(): string
    {
        return '15 minutes';
    }

    public function run(): void
    {
        $this->check();
    }

    /**
     * @return array{failed: int, released: int, errors: int}
     */
    public function check(): array
    {
        $now = \DateTimeImmutable::createFromInterface($this->clock->now());
        $cutoff = $now->modify(\sprintf('-%d seconds', self::STALL_SECONDS));

        /** @var list<array{id: string}> $stalled */
        $stalled = $this->connection->fetchAllAssociative(
            'SELECT id FROM import WHERE state IN (?) AND COALESCE(progressed_at, started_at, created_at) < ? ORDER BY id',
            [array_map(static fn (ImportState $state): string => $state->value, self::WORKING), $cutoff],
            [ArrayParameterType::STRING, Types::DATETIME_IMMUTABLE],
        );

        $failed = 0;
        $errors = 0;
        $released = 0;
        foreach ($stalled as $row) {
            try {
                $failed += $this->fail($row['id'], $now, $cutoff);
            } catch (\Throwable $error) {
                ++$errors;
                $this->logger->error('Import health check could not fail import {import}: {class}', ['import' => $row['id'], 'class' => $error::class, 'exception' => $error]);
            }
        }
        // Targets with waiting imports and none running: the one that held them just failed, or an earlier release did not finish.
        foreach ($this->orphanedQueues() as $queue) {
            try {
                $this->gate->release($queue['target_key']);
                ++$released;
            } catch (\Throwable $error) {
                ++$errors;
                $this->logger->error('Import health check could not release target {target}: {class}', ['target' => $queue['target_key'], 'class' => $error::class, 'exception' => $error]);
            }
        }

        return ['failed' => $failed, 'released' => $released, 'errors' => $errors];
    }

    /**
     * @return list<array{target_key: string}>
     */
    private function orphanedQueues(): array
    {
        /** @var list<array{target_key: string}> $queues */
        $queues = $this->connection->fetchAllAssociative(
            'SELECT DISTINCT q.target_key FROM import q WHERE q.state = ?'
            .' AND NOT EXISTS (SELECT 1 FROM import b WHERE b.target_key = q.target_key AND b.state IN (?))'
            .' ORDER BY q.target_key',
            [ImportState::Queued->value, [ImportState::Running->value, ImportState::Undoing->value]],
            [Types::STRING, ArrayParameterType::STRING],
        );

        return $queues;
    }

    /**
     * @return int 1 when the import was failed, 0 when it moved on in the meantime
     */
    private function fail(string $id, \DateTimeImmutable $now, \DateTimeImmutable $cutoff): int
    {
        return $this->imports->transactional(function () use ($id, $now, $cutoff): int {
            $import = $this->imports->findLocked($id);
            // Re-checked under the lock: a chunk may have finished since the query.
            if (!$import instanceof Import || !\in_array($import->state(), self::WORKING, true) || $import->progressedAt() >= $cutoff) {
                return 0;
            }
            $import->fail('import.failure.stalled', $now);

            return 1;
        });
    }
}
