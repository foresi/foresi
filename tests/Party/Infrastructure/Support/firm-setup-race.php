<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

use Foresi\Tests\Party\Infrastructure\Support\FirmSetUpWorker;

/*
 * One process of the parallel firm setup test, run from the repository root with
 * DATABASE_URL set.
 *
 *   firm-setup-race.php seed                 Rebuilds the schema, without a firm.
 *   firm-setup-race.php run <name> <startAt> Sets up the firm at the time; prints the outcome as JSON.
 *   firm-setup-race.php inspect              Prints the stored firms and VAT statuses as JSON.
 */
require dirname(__DIR__, 3).'/bootstrap.php';

match ($argv[1]) {
    'seed' => FirmSetUpWorker::seed(),
    'run' => print json_encode(FirmSetUpWorker::perform($argv[2], (float) $argv[3]), \JSON_THROW_ON_ERROR),
    'inspect' => print json_encode(FirmSetUpWorker::inspect(), \JSON_THROW_ON_ERROR),
    default => throw new InvalidArgumentException('Unknown command.'),
};
