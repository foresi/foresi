<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Invoicing\Support;

use Foresi\Invoicing\Contract\IssuedDocument;
use Foresi\Invoicing\Contract\Output\PaymentCode;
use Foresi\Invoicing\Contract\Output\PaymentCodeFormat;

/**
 * A payment code format of a test: the same payload with the document's number for
 * every document, or none. It counts how often it was asked.
 */
final class FixedPaymentCode implements PaymentCodeFormat
{
    public int $asked = 0;

    public function __construct(private readonly string $key, private readonly bool $applies = true)
    {
    }

    public function key(): string
    {
        return $this->key;
    }

    public function for(IssuedDocument $document): ?PaymentCode
    {
        ++$this->asked;

        return $this->applies ? new PaymentCode($this->key, strtoupper($this->key).':'.$document->number, 'Code '.$this->key) : null;
    }
}
