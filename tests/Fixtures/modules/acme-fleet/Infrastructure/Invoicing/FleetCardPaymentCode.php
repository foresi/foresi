<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Acme\Fleet\Infrastructure\Invoicing;

use Foresi\Invoicing\Contract\IssuedDocument;
use Foresi\Invoicing\Contract\Output\PaymentCode;
use Foresi\Invoicing\Contract\Output\PaymentCodeFormat;
use Foresi\Invoicing\Contract\PaymentMethod;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

/**
 * A payment code of another vendor (module API 3.1): a document paid by card gets a
 * code that the fleet's card terminal reads, with the number and the amount to pay.
 * After the country's and the regional codes, so it never takes the PDF's one slot
 * from them.
 */
#[AsTaggedItem(priority: 100)]
final readonly class FleetCardPaymentCode implements PaymentCodeFormat
{
    public const string KEY = 'acme_fleet_card';

    public function key(): string
    {
        return self::KEY;
    }

    public function for(IssuedDocument $document): ?PaymentCode
    {
        if (PaymentMethod::Card !== $document->paymentMethod) {
            return null;
        }
        $toPay = $document->toPay();

        return new PaymentCode(self::KEY, \sprintf('ACMEFLEET:%s:%d:%s', $document->number, $toPay->minor(), $toPay->currency()->code()), 'Fleet card');
    }
}
