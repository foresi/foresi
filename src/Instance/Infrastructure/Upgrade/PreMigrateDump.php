<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Instance\Infrastructure\Upgrade;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The copy of the database an upgrade takes before it migrates, into the
 * backup directory: `pre-migrate-<from>-<to>.dump` from pg_dump in its custom
 * format (restore it with pg_restore), or `.sqlite`, a consistent copy of an
 * SQLite database made with VACUUM INTO. Only the newest KEEP are kept. It is
 * the way back from a migration that went wrong, not a backup: those are
 * ops/backup.sh or the snapshots of the volume.
 */
final readonly class PreMigrateDump
{
    public const int KEEP = 3;
    public const string PREFIX = 'pre-migrate-';

    public function __construct(
        private Connection $connection,
        #[Autowire(param: 'app.backup_dir')]
        private string $directory,
        /** The pg_dump command, such as /usr/lib/postgresql/17/bin/pg_dump; its major version must be the server's. */
        #[Autowire(env: 'PG_DUMP')]
        private string $pgDump,
    ) {
    }

    /**
     * Dumps the database and returns the file.
     *
     * @throws \RuntimeException when the dump fails; nothing is left of it then
     */
    public function dump(string $from, string $to): string
    {
        if (!is_dir($this->directory) && !mkdir($this->directory, 0o700, true) && !is_dir($this->directory)) {
            throw new \RuntimeException(\sprintf('The backup directory %s cannot be created.', $this->directory));
        }
        $platform = $this->connection->getDatabasePlatform();
        $file = \sprintf('%s/%s%s-%s.%s', $this->directory, self::PREFIX, $this->short($from), $this->short($to), $platform instanceof SQLitePlatform ? 'sqlite' : 'dump');
        $partial = $file.'.partial';
        @unlink($partial);
        try {
            match (true) {
                $platform instanceof PostgreSQLPlatform => $this->pgDump($partial),
                $platform instanceof SQLitePlatform => $this->connection->executeStatement('VACUUM INTO ?', [$partial]),
                default => throw new \RuntimeException(\sprintf('No dump is made of a %s database; back it up yourself and run the upgrade with --no-backup.', $platform::class)),
            };
            if (!is_file($partial) || 0 === filesize($partial)) {
                throw new \RuntimeException('The dump is empty.');
            }
            chmod($partial, 0o600);
            rename($partial, $file);
        } finally {
            @unlink($partial);
        }
        $this->prune();

        return $file;
    }

    /**
     * Removes all but the newest KEEP dumps.
     */
    private function prune(): void
    {
        $found = glob($this->directory.'/'.self::PREFIX.'*');
        $files = array_filter(
            false === $found ? [] : $found,
            static fn (string $file): bool => str_ends_with($file, '.dump') || str_ends_with($file, '.sqlite'),
        );
        usort($files, static fn (string $a, string $b): int => [filemtime($b), $b] <=> [filemtime($a), $a]);
        foreach (\array_slice($files, self::KEEP) as $old) {
            unlink($old);
        }
    }

    private function pgDump(string $file): void
    {
        $params = $this->connection->getParams();
        // The connection goes in the environment, so the password is never on a command line.
        $env = [];
        foreach (['PGHOST' => 'host', 'PGPORT' => 'port', 'PGUSER' => 'user', 'PGPASSWORD' => 'password', 'PGDATABASE' => 'dbname', 'PGSSLMODE' => 'sslmode'] as $variable => $param) {
            $value = $params[$param] ?? null;
            if (\is_string($value) || \is_int($value)) {
                $env[$variable] = (string) $value;
            }
        }
        $command = preg_split('/\s+/', trim($this->pgDump), -1, \PREG_SPLIT_NO_EMPTY);
        $command = [...(false === $command || [] === $command ? ['pg_dump'] : $command), '--format=custom', '--no-owner', '--no-privileges'];
        // pg_dump writes to its standard output, so a pg_dump in another container works too.
        $process = proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => ['file', $file, 'w'], 2 => ['pipe', 'w']], $pipes, null, [...getenv(), ...$env]);
        if (!\is_resource($process)) {
            throw new \RuntimeException(\sprintf('%s cannot be started.', $command[0]));
        }
        $errors = stream_get_contents($pipes[2]);
        fclose($pipes[2]);
        $status = proc_close($process);
        if (0 !== $status) {
            throw new \RuntimeException(\sprintf('%s failed with exit code %d: %s', implode(' ', $command), $status, trim((string) $errors)));
        }
    }

    /**
     * The timestamp of a migration version, or the whole name when it has none.
     */
    private function short(string $version): string
    {
        return 1 === preg_match('/Version(\d+)$/', $version, $match) ? $match[1] : preg_replace('/\W+/', '_', $version) ?? 'unknown';
    }
}
