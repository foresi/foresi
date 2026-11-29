<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Country\Integration\Invoicing\CzechRepublic;

use Foresi\Invoicing\Contract\IssuedDocument;
use Foresi\Invoicing\Contract\Output\PaymentCode;
use Foresi\Invoicing\Contract\Output\PaymentCodeFormat;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

/**
 * The QR Platba+F code (SPAYD with the invoice part) of a document in crowns paid
 * by bank transfer. A country's own code, so it comes before the regional ones.
 */
#[AsTaggedItem(priority: 300)]
final readonly class SpaydPaymentCode implements PaymentCodeFormat
{
    public const string KEY = 'spayd';
    public const string CAPTION = 'QR Platba+F';

    public function __construct(private QrPlatba $qr)
    {
    }

    public function key(): string
    {
        return self::KEY;
    }

    public function for(IssuedDocument $document): ?PaymentCode
    {
        $payload = $this->qr->for($document);

        return null === $payload ? null : new PaymentCode(self::KEY, $payload, self::CAPTION);
    }
}
