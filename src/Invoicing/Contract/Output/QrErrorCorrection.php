<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Invoicing\Contract\Output;

/**
 * The error correction level of a QR code (ISO/IEC 18004), as its standard asks.
 *
 * @since module API 3.1
 */
enum QrErrorCorrection: string
{
    case Low = 'L';
    case Medium = 'M';
    case Quartile = 'Q';
    case High = 'H';
}
