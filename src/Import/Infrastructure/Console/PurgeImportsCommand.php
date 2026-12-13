<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Import\Infrastructure\Console;

use Foresi\Import\Infrastructure\Maintenance\PurgeImports;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Runs the daily purge of the schedule on demand (PurgeImports).
 */
#[AsCommand(
    name: 'app:import:purge',
    description: 'Delete the files and staged rows of imports that ended more than 30 days ago',
    help: <<<'HELP'
    Deletes the source file, the staged rows and the staged missing records of imports that ended
    more than 30 days ago. Imports that never ended and are older than 30 days (waiting for the user)
    are cancelled first. The import record and its counters stay, and an import can no longer be undone
    once purged. The worker runs it once a day on the schedule, so no cron is needed; run it by hand to
    purge at once. It works on the whole instance and is safe to repeat.
    HELP,
)]
final readonly class PurgeImportsCommand
{
    public function __construct(private PurgeImports $purge)
    {
    }

    public function __invoke(SymfonyStyle $io): int
    {
        $done = $this->purge->purge();

        $io->success(\sprintf('Purged %d imports (%d cancelled): %d files and %d rows deleted.', $done['imports'], $done['cancelled'], $done['files'], $done['rows']));

        return Command::SUCCESS;
    }
}
