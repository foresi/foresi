<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Invoicing\Application\Api;

/**
 * A payment cancelled over the API, with the tax documents it had issued on
 * advance invoices: each went to the trash, or stays because the customer got it.
 */
final readonly class CancelledPayment
{
    /**
     * @param list<array{id: string, number: string, trashed: bool}> $taxDocuments
     */
    public function __construct(public string $paymentId, public array $taxDocuments)
    {
    }
}
