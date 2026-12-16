<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Invoicing\Domain;

use Foresi\Invoicing\Contract\DocumentLanguage;
use Foresi\Invoicing\Contract\PaymentMethod;
use Foresi\Invoicing\Contract\RecurringDelivery;
use Foresi\Invoicing\Contract\TaxPointRule;
use Foresi\Party\Domain\Party;
use Foresi\Shared\Domain\Schedule\Recurrence;

/**
 * What a person sets on a recurring template, on creation and on every edit.
 * Without a series each occurrence takes the firm's default one on its day.
 */
final readonly class RecurringContent
{
    public function __construct(
        public ?Series $series,
        public Party $customer,
        public PaymentMethod $paymentMethod,
        public ?string $bankAccount,
        public string $constantSymbol,
        public string $orderNumber,
        public string $description,
        public string $textBefore,
        public string $textAfter,
        public DocumentLanguage $language,
        public Recurrence $recurrence,
        public TaxPointRule $taxPoint,
        public int $dueDays,
        public RecurringDelivery $delivery,
        public string $name = '',
        public bool $copyToMe = true,
        public bool $copyToOthers = true,
    ) {
    }
}
