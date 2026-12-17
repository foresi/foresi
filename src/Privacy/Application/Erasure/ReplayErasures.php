<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Privacy\Application\Erasure;

use Foresi\Instance\Contract\UpgradeStep;
use Foresi\Privacy\Application\Erasure\Ledger\ErasureLedger;

/**
 * After a restore, applies again the erasures of the ledger file that the
 * restored database lacks (ADR 0064): backups are never rewritten, so a
 * person erased since the backup is erased again before anyone works on the
 * restored data. On any other upgrade every line is known and nothing runs.
 */
final readonly class ReplayErasures implements UpgradeStep
{
    public const string NAME = 'privacy-erasure-replay';

    public function __construct(
        private ErasureLedger $ledger,
        private Erasures $erasures,
    ) {
    }

    public function name(): string
    {
        return self::NAME;
    }

    public function run(): ?string
    {
        $applied = 0;
        foreach ($this->ledger->lines() as $line) {
            $applied += $this->erasures->replay($line) ? 1 : 0;
        }

        return 0 === $applied ? null : \sprintf('Applied again %d erasures of personal data from the erasure ledger, which the database lacked.', $applied);
    }
}
