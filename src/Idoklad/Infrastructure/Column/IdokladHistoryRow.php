<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Idoklad\Infrastructure\Column;

/**
 * A pull or an import run as a row of the history: what it was and its state as the screen says
 * them, with their values the filters compare.
 */
final readonly class IdokladHistoryRow
{
    /**
     * @param array{label: string, tone: string, hint?: string|null} $badge
     * @param string|null                                            $href  where a run's report is; null for a pull
     */
    public function __construct(
        public string $id,
        public \DateTimeImmutable $at,
        public string $kind,
        public string $what,
        public int $records,
        public ?int $requests,
        public string $state,
        public array $badge,
        public ?string $href,
    ) {
    }
}
