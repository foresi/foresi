<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Invoicing\Infrastructure\Mcp;

use Foresi\Invoicing\Application\Api\InvoicingRefused;
use Foresi\Invoicing\Application\Api\SendWrites;
use Foresi\Invoicing\Infrastructure\Api\InvoiceSendApiController;
use Foresi\Invoicing\Infrastructure\Api\InvoiceSendJson;
use Foresi\Shared\Contract\Mcp\ReadTool;
use Foresi\Shared\Contract\Mcp\StaffOnlyTool;
use Foresi\Shared\Contract\Mcp\ToolOutput;
use Foresi\Shared\Contract\Mcp\ToolRefusal;
use Foresi\Shared\Contract\Mcp\ToolSchema;

/**
 * The sends of a sales document, as GET /api/v1/invoices/{id}/sends writes them.
 */
final readonly class ListInvoiceSendsTool implements ReadTool, StaffOnlyTool
{
    public function __construct(private SendWrites $writes)
    {
    }

    public function name(): string
    {
        return 'foresi_list_invoice_sends';
    }

    public function title(): string
    {
        return 'List the sends of an invoice';
    }

    public function scope(): string
    {
        return InvoiceSendApiController::READ_SCOPE;
    }

    public function description(): string
    {
        return 'Returns the e-mails of a sales document to its customer, oldest first, reminders included: for each its status (queued, sent once the mail server took it, failed, cancelled), purpose, the addresses in to and cc, the copy, the subject and text, when it was queued, sent, failed or cancelled, the tries, an error code, and when the customer first opened the link and how often. Find the id with foresi_search_invoices.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => ['invoice_id' => ToolSchema::idSchema('The id of the sales document, as foresi_search_invoices returns it.')],
            'required' => ['invoice_id'],
            'additionalProperties' => false,
        ];
    }

    public function call(array $arguments): ToolOutput
    {
        try {
            $sends = $this->writes->sends(ToolSchema::text($arguments, 'invoice_id') ?? '');
        } catch (InvoicingRefused $refused) {
            throw ToolRefusal::of($refused);
        }

        return new ToolOutput(array_map(InvoiceSendJson::send(...), $sends), [] === $sends ? 'The document was never e-mailed.' : 'The sends of the document, oldest first.');
    }

    public function staffOnly(): bool
    {
        return true;
    }
}
