<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Deals\Application;

use Foresi\Deals\Domain\DealStatus;

/**
 * Which deals a list holds: those not in the trash, narrowed by each
 * criterion given; null leaves it open. The text is looked for in the title,
 * without regard to case.
 */
final readonly class DealFilter
{
    public function __construct(
        public ?DealStatus $status = null,
        public ?string $stageId = null,
        public ?string $ownerUserId = null,
        public ?string $clientPartyId = null,
        public ?string $text = null,
        /**
         * A deal that carries any of these tags (spec 36.18): the correlated rows of its tags
         * ("<entity> <alias> WHERE <correlation>" of the deal as "d"), the expression of a
         * tag's id in them, and the ids; null for any deal.
         *
         * @var array{string, string, list<string>}|null
         */
        public ?array $tagged = null,
    ) {
    }
}
