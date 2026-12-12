<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Invoicing\Infrastructure\Api\Operation;

use Foresi\Invoicing\Application\Api\PaymentWrites;
use Foresi\Invoicing\Application\Api\RecordPaymentInput;
use Foresi\Invoicing\Application\Query\PaymentDetails;
use Foresi\Invoicing\Infrastructure\Api\PaymentApiController;
use Foresi\Invoicing\Infrastructure\Api\PaymentJson;
use Foresi\Party\Application\InstanceFirm;
use Foresi\Shared\Contract\Operation\OperationHandler;
use Foresi\Shared\Contract\Operation\OperationOutput;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * payments.record: the payment as GET /api/v1/payments/{id} answers it, with the
 * tax document it issued on an advance invoice, or whether one waits.
 */
final readonly class RecordPaymentHandler implements OperationHandler
{
    public function __construct(private PaymentWrites $writes, private PaymentDetails $details, private InstanceFirm $instanceFirm, private UrlGeneratorInterface $urls)
    {
    }

    public static function input(): string
    {
        return RecordPaymentInput::class;
    }

    public function handle(object $input): OperationOutput
    {
        \assert($input instanceof RecordPaymentInput);
        $recorded = $this->writes->record($input);

        return new OperationOutput(
            PaymentJson::row($this->details->of($recorded->paymentId), $this->instanceFirm->get()) + [
                'tax_document' => null === $recorded->taxDocumentId ? null : ['id' => $recorded->taxDocumentId, 'number' => $recorded->taxDocumentNumber],
                'tax_document_waiting' => $recorded->taxDocumentWaiting,
            ],
            'Recorded the payment.',
            $this->urls->generate(PaymentApiController::SHOW, ['id' => $recorded->paymentId]),
        );
    }
}
