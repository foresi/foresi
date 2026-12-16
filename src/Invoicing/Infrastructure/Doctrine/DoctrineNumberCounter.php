<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Invoicing\Infrastructure\Doctrine;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\ParameterType;
use Foresi\Invoicing\Application\NumberCounter;
use Foresi\Invoicing\Application\SequenceOutOfRange;
use Foresi\Invoicing\Contract\SeriesFormat;
use Foresi\Invoicing\Domain\Series;
use Foresi\Shared\Domain\Id;

/**
 * One atomic statement per change, the same on SQLite and PostgreSQL. The row lock
 * of the upsert is the whole of the concurrency control: a second transaction
 * waits at this statement until the first commits, then counts on from its value,
 * so nothing is read before it and no number can be taken twice. The statements
 * are read to the end, which is what finishes a RETURNING statement on SQLite.
 */
final readonly class DoctrineNumberCounter implements NumberCounter
{
    private const string NEXT = <<<'SQL'
        INSERT INTO series_counter (id, series_id, period, last_value)
        VALUES (:id, :series, :period, :start)
        ON CONFLICT (series_id, period) DO UPDATE
        SET last_value = CASE WHEN series_counter.last_value + 1 < :start THEN :start ELSE series_counter.last_value + 1 END
        RETURNING last_value
        SQL;

    private const string ADVANCE = <<<'SQL'
        INSERT INTO series_counter (id, series_id, period, last_value)
        VALUES (:id, :series, :period, :start)
        ON CONFLICT (series_id, period) DO UPDATE
        SET last_value = CASE WHEN series_counter.last_value < :start THEN :start ELSE series_counter.last_value END
        SQL;

    /** PostgreSQL refuses a value above its integer column; SQLite stores it, so it is checked here. */
    private const string NUMERIC_OUT_OF_RANGE = '22003';

    private const string LAST = 'SELECT last_value FROM series_counter WHERE series_id = :series AND period = :period';

    public function __construct(private Connection $connection)
    {
    }

    public function peek(Series $series, \DateTimeImmutable $date): string
    {
        $format = $series->format();
        $period = $format->period($date);

        return $format->render($date, max($this->last($series, $period) + 1, $series->startFor($period)));
    }

    public function next(Series $series, \DateTimeImmutable $date): string
    {
        $format = $series->format();
        $period = $format->period($date);
        try {
            $given = $this->connection->fetchFirstColumn(self::NEXT, $this->values($series, $period, $series->startFor($period)), ['start' => ParameterType::INTEGER]);
        } catch (DriverException $failure) {
            throw self::NUMERIC_OUT_OF_RANGE === $failure->getSQLState() ? new SequenceOutOfRange('The series has no number left.', previous: $failure) : $failure;
        }

        $sequence = $this->sequence($given[0]);
        if ($sequence > SeriesFormat::MAX_SEQUENCE) {
            // The caller's rollback takes this value back out of the counter.
            throw new SequenceOutOfRange('The series has no number left.');
        }

        return $format->render($date, $sequence);
    }

    public function advanceTo(Series $series, \DateTimeImmutable $date, int $sequence): void
    {
        if ($sequence < 1) {
            return;
        }
        if ($sequence > SeriesFormat::MAX_SEQUENCE) {
            throw new SequenceOutOfRange('The counter cannot hold this sequence.');
        }

        $this->connection->executeStatement(self::ADVANCE, $this->values($series, $series->format()->period($date), $sequence), ['start' => ParameterType::INTEGER]);
    }

    public function last(Series $series, string $period): int
    {
        $last = $this->connection->fetchOne(self::LAST, ['series' => $series->id(), 'period' => $period]);

        return false === $last ? 0 : $this->sequence($last);
    }

    private function sequence(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : throw new \LogicException('A counter holds a number.');
    }

    /**
     * @return array<string, int|string>
     */
    private function values(Series $series, string $period, int $start): array
    {
        return ['id' => Id::generate(), 'series' => $series->id(), 'period' => $period, 'start' => $start];
    }
}
