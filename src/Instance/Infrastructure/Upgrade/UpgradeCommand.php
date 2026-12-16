<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Instance\Infrastructure\Upgrade;

use Foresi\Instance\Contract\UpgradeStep;
use Foresi\Shared\Infrastructure\Migration\MigrationHistoryRename;
use Foresi\Shared\Infrastructure\Migration\MigrationRebase;
use Foresi\Shared\Infrastructure\Migration\RebaseState;
use Foresi\Shared\Infrastructure\View\SyncViewsCommand;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * Every step that brings a database to the code of this release, in one
 * command that ops/deploy.sh, the Ploi script and the image all run (ADR 0056).
 */
#[AsCommand(
    name: 'app:upgrade',
    description: 'Bring the database to this release: lock, check, dump, migrate and sync the default views',
    help: <<<'HELP'
    Runs every step of an upgrade, in order, and stops at the first that fails:

      1. checks that the required settings are set (in the prod environment);
      2. takes the upgrade lock, so a second upgrade of the same database waits (--lock-timeout);
      3. renames the executed migrations of the modules that changed their name (app:migrations:rename);
      4. stops when the database is still on the global migration history (app:migrations:rebase --check);
      5. refuses a database that a newer Foresi migrated: run that version, or restore the backup;
      6. dumps the database into the backup directory when migrations are pending (not with --no-backup);
      7. runs the pending migrations in one transaction, all of them or none;
      8. stores the default views of the installed modules (app:views:sync);
      9. runs the upgrade steps of the installed modules, such as applying again the erasures of
         personal data that a restored database lacks.

    Running it again changes nothing. The exit code is 0 when the database is up to date, 2 when it is
    on the global migration history and was left alone, and 1 otherwise. See docs/upgrading.md.
    HELP,
)]
final readonly class UpgradeCommand
{
    public const int GLOBAL_HISTORY = 2;

    public function __construct(
        private UpgradeLock $lock,
        private MigrationHistoryRename $rename,
        private MigrationRebase $rebase,
        private UpgradeMigrations $migrations,
        private PreMigrateDump $dump,
        private SyncViewsCommand $syncViews,
        /** @var iterable<UpgradeStep> */
        #[AutowireIterator(UpgradeStep::TAG)]
        private iterable $steps,
        #[Autowire(param: 'kernel.environment')]
        private string $environment,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Option(description: 'Migrate without dumping the database first, such as when the volume is snapshotted')]
        bool $noBackup = false,
        #[Option(description: 'How many seconds to wait for another upgrade of the same database')]
        int $lockTimeout = 600,
    ): int {
        if ('prod' === $this->environment) {
            $missing = RequiredSettings::missing([...getenv(), ...$_ENV, ...$_SERVER]);
            if ([] !== $missing) {
                $io->error(\sprintf('Nothing was changed: set %s (docs/reference/environment.md).', implode(', ', $missing)));

                return Command::FAILURE;
            }
        }

        $lock = $this->lock->acquire($lockTimeout);
        if (!$lock instanceof \Symfony\Component\Lock\LockInterface) {
            $io->error(\sprintf('Another upgrade of this database is still running after %d seconds; nothing was changed.', $lockTimeout));

            return Command::FAILURE;
        }
        try {
            return $this->upgrade($io, !$noBackup);
        } finally {
            $lock->release();
        }
    }

    private function upgrade(SymfonyStyle $io, bool $backup): int
    {
        $plan = $this->rename->plan();
        if ([] !== $plan['conflicts']) {
            $io->error(['Nothing was changed: the migration history has an old and a new row of one version (app:migrations:rename --check).', ...$plan['conflicts']]);

            return Command::FAILURE;
        }
        if ([] !== $plan['due']) {
            $this->rename->rename();
            $io->writeln(\sprintf('Renamed %d executed migrations of modules that changed their name.', \count($plan['due'])));
        }

        $state = $this->rebase->state();
        if (RebaseState::Global === $state) {
            $io->warning([
                'The database is on the global migration history, from before Foresi 0.9.0: nothing was migrated.',
                'Back it up, then run app:migrations:rebase and this command again (docs/upgrading.md).',
            ]);

            return self::GLOBAL_HISTORY;
        }
        if (RebaseState::Mixed === $state) {
            $io->error('Nothing was migrated: the migration history is neither the global one nor the module baselines (app:migrations:rebase --check).');

            return Command::FAILURE;
        }

        $newer = $this->migrations->newer();
        if ([] !== $newer) {
            $io->error([
                'Nothing was migrated: a newer Foresi migrated this database. Run that version, or restore the backup taken before it (docs/upgrading.md).',
                'Migrations this release does not know: '.implode(', ', $newer),
            ]);

            return Command::FAILURE;
        }
        $removed = $this->migrations->ofRemovedModules();
        if ([] !== $removed) {
            $io->note(\sprintf('%d executed migrations belong to modules no longer installed; their tables stay.', \count($removed)));
        }

        $pending = $this->migrations->pending();
        if ([] === $pending) {
            $io->writeln('No pending migrations.');
        } else {
            $current = $this->migrations->current();
            if (!$backup) {
                $io->writeln('Pending migrations: no dump first (--no-backup).');
            } elseif (null === $current) {
                $io->writeln('A new database: nothing to dump.');
            } else {
                try {
                    $io->writeln('Dumped the database to '.$this->dump->dump($current, $pending[array_key_last($pending)]));
                } catch (\RuntimeException $failure) {
                    $io->error(['Nothing was migrated: the dump before the migrations failed. Fix it, or back up yourself and run with --no-backup.', $failure->getMessage()]);

                    return Command::FAILURE;
                }
            }
            $ran = $this->migrations->migrate();
            $io->writeln(\sprintf('Ran %d migrations.', \count($ran)));
        }

        if (Command::SUCCESS !== ($this->syncViews)($io)) {
            return Command::FAILURE;
        }
        foreach ($this->steps as $step) {
            try {
                $done = $step->run();
            } catch (\Throwable $failure) {
                $io->error([\sprintf('The upgrade step %s failed; the migrations stay. Fix it and run this command again.', $step->name()), $failure->getMessage()]);

                return Command::FAILURE;
            }
            if (null !== $done) {
                $io->writeln($done);
            }
        }
        $io->success('The database is up to date with this release.');

        return Command::SUCCESS;
    }
}
