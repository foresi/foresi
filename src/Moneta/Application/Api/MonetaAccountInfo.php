<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Moneta\Application\Api;

use Foresi\Shared\Domain\Currency;

final readonly class MonetaAccountInfo
{
    public function __construct(
        public string $id,
        public string $iban,
        public Currency $currency,
        public ?string $product,
        public ?string $owner,
    ) {
    }
}
