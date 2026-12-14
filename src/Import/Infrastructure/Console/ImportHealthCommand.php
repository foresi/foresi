<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Import\Infrastructure\Console;

use Foresi\Import\Infrastructure\Maintenance\ImportHealthCheck;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Runs the import health check of the schedule on demand (ImportHealthCheck).
 */
#[AsCommand(
    name: 'app:import:health',
    description: 'Fail imports that stopped moving and start the imports queued behind them',
    help: <<<'HELP'
    Fails imports that stopped moving and starts the imports queued behind them. An import in
    Reading, Checking, Running or Undoing that changed neither state nor counters for four hours is
    marked Failed, and every target with queued imports and none running then starts its oldest queued
    import. The worker runs it every 15 minutes on the schedule, so no cron is needed; run it by hand
    to check at once. It changes imports of the whole instance, it does not re-send lost messages, and
    a failed import can be uploaded again. It is safe to repeat; a release that failed is repaired by
    the next run. It exits with 1 when an import could not be failed or a queue not released.
    HELP,
)]
final readonly class ImportHealthCommand
{
    public function __construct(private ImportHealthCheck $check)
    {
    }

    public function __invoke(SymfonyStyle $io): int
    {
        $done = $this->check->check();

        $io->success(\sprintf('Failed %d stalled imports, released %d waiting queues.', $done['failed'], $done['released']));

        return 0 === $done['errors'] ? Command::SUCCESS : Command::FAILURE;
    }
}
