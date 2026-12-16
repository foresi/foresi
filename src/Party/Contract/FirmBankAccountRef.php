<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Party\Contract;

use Foresi\Shared\Domain\Currency;

/**
 * A bank account of the firm as another module's record points to it, such as
 * the account of a bank movement (since module API 4.0). Map the association to
 * this interface; Party resolves it to its entity.
 */
interface FirmBankAccountRef
{
    public function id(): string;

    public function iban(): string;

    public function currency(): Currency;

    public function label(): string;

    public function isArchived(): bool;
}
