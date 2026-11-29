<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Invoicing\Contract\Output;

/**
 * The payment code of a document: the text a QR code encodes, and the label shown
 * beside it.
 *
 * @since module API 3.1
 */
final readonly class PaymentCode
{
    /**
     * @param string $format  the key of the format that made it
     * @param string $payload the text the QR code encodes
     * @param string $caption the name of the code shown with it, such as "QR Platba+F" or "GiroCode"
     */
    public function __construct(
        public string $format,
        public string $payload,
        public string $caption,
        public QrErrorCorrection $errorCorrection = QrErrorCorrection::Medium,
    ) {
        if (in_array('', [$format, $payload, $caption], true)) {
            throw new \InvalidArgumentException('A payment code needs a format, a payload and a caption.');
        }
    }
}
