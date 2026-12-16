<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Invoicing\Infrastructure\Api\Operation;

use Foresi\Invoicing\Application\Api\SendInvoiceInput;
use Foresi\Invoicing\Application\Api\SendWrites;
use Foresi\Invoicing\Infrastructure\Api\InvoiceSendApiController;
use Foresi\Invoicing\Infrastructure\Api\InvoiceSendJson;
use Foresi\Shared\Contract\Operation\OperationHandler;
use Foresi\Shared\Contract\Operation\OperationOutput;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * invoices.send: the send as queued, as GET /api/v1/invoices/{id}/sends lists it.
 */
final readonly class SendInvoiceHandler implements OperationHandler
{
    public function __construct(private SendWrites $writes, private UrlGeneratorInterface $urls)
    {
    }

    public static function input(): string
    {
        return SendInvoiceInput::class;
    }

    public function handle(object $input): OperationOutput
    {
        \assert($input instanceof SendInvoiceInput);
        $send = $this->writes->send($input);

        return new OperationOutput(
            InvoiceSendJson::send($send),
            'Queued the document to be e-mailed.',
            $this->urls->generate(InvoiceSendApiController::LIST, ['invoiceId' => $send->invoice()->id()]),
        );
    }
}
