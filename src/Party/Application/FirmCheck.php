<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Party\Application;

/**
 * What FirmRules found in the values of a firm: the checked input, or the
 * reason of each field that cannot be used.
 */
final readonly class FirmCheck
{
    /**
     * @param array<string, string> $problems the reason by field, in the order of the fields; empty when $input is set
     */
    public function __construct(public ?LegalEntityInput $input, public array $problems)
    {
    }

    /**
     * The first problem as a refusal, for a client that is answered one at a time.
     */
    public function refusal(): FirmRefused
    {
        foreach ($this->problems as $field => $reason) {
            return FirmRefused::invalid($reason, $field, FirmRules::MESSAGES[$reason] ?? 'The value cannot be used.');
        }

        throw new \LogicException('The values of the firm have no problem.');
    }
}
