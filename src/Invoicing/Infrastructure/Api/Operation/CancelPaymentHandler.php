<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Invoicing\Infrastructure\Api\Operation;

use Foresi\Invoicing\Application\Api\CancelPaymentInput;
use Foresi\Invoicing\Application\Api\PaymentWrites;
use Foresi\Invoicing\Application\Query\PaymentDetails;
use Foresi\Invoicing\Infrastructure\Api\PaymentJson;
use Foresi\Party\Application\InstanceFirm;
use Foresi\Shared\Contract\Operation\OperationHandler;
use Foresi\Shared\Contract\Operation\OperationOutput;

/**
 * payments.cancel: the payment as cancelled, paying nothing any more, with what
 * happened to the tax documents it had issued.
 */
final readonly class CancelPaymentHandler implements OperationHandler
{
    public function __construct(private PaymentWrites $writes, private PaymentDetails $details, private InstanceFirm $instanceFirm)
    {
    }

    public static function input(): string
    {
        return CancelPaymentInput::class;
    }

    public function handle(object $input): OperationOutput
    {
        \assert($input instanceof CancelPaymentInput);
        $cancelled = $this->writes->cancel($input);

        return new OperationOutput(
            PaymentJson::row($this->details->of($cancelled->paymentId), $this->instanceFirm->get()) + ['tax_documents' => $cancelled->taxDocuments],
            'Cancelled the payment.',
        );
    }
}
