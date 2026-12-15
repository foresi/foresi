<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Invoicing\Contract;

/**
 * No recurring invoice has the id (since module API 4.0).
 */
final class UnknownRecurringInvoice extends \RuntimeException
{
}
