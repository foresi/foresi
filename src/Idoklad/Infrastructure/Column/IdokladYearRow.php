<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Idoklad\Infrastructure\Column;

use Foresi\Invoicing\Contract\DocumentLanguage;
use Foresi\Shared\Domain\Money;

/**
 * The documents of one year in the report of a check or a run, those of iDoklad against those of
 * Foresi, whose amounts are written in the person's language.
 */
final readonly class IdokladYearRow
{
    /**
     * @param string $year empty for documents without a day of issue
     */
    public function __construct(
        public string $year,
        public int $idoklad,
        public Money $idokladSum,
        public int $foresi,
        public Money $foresiSum,
        public int $unexplained,
        public int $foreign,
        public DocumentLanguage $language,
    ) {
    }

    public function difference(): Money
    {
        return $this->idokladSum->minus($this->foresiSum);
    }

    public function differs(): bool
    {
        return 0 !== $this->difference()->minor();
    }
}
