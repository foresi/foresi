<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Timesheet\Integration\Invoicing\Api;

use Foresi\Shared\Infrastructure\Operation\InputMapper;
use Foresi\Shared\Infrastructure\Operation\InputSchema;
use Foresi\Shared\Infrastructure\Operation\Operations;

/**
 * An invoice of time previewed from the fields of the invoice itself, read as
 * the operation reads them, so the preview and the issue never differ in what
 * they accept.
 */
final readonly class TimeInvoicePreviews
{
    /** The operation whose fields a preview takes. */
    public const string INVOICE = 'time_entries.invoice';

    public function __construct(private Operations $operations, private TimeInvoiceApi $api)
    {
    }

    /**
     * @param array<mixed> $sent the fields of the invoice by wire name
     *
     * @return array<string, mixed>
     */
    public function of(array $sent): array
    {
        $input = InputMapper::map($this->operations->get(self::INVOICE), $sent);
        \assert($input instanceof InvoiceTimeInput);

        return $this->api->preview($input);
    }

    /**
     * @return array<string, mixed> the JSON Schema of the fields, those of the invoice
     */
    public function schema(): array
    {
        return InputSchema::of($this->operations->get(self::INVOICE)->fields);
    }
}
