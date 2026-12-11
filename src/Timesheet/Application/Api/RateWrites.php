<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Timesheet\Application\Api;

use Foresi\Shared\Domain\Currency;
use Foresi\Shared\Domain\Money;
use Foresi\Timesheet\Application\ProjectTimeSettings;
use Foresi\Timesheet\Application\TimeRefused;
use Foresi\Work\Application\WorkRefused;

/**
 * The project's own hourly rate over the API and MCP (ADR 0032), set by the
 * use case the project's settings run.
 */
final readonly class RateWrites
{
    public function __construct(private ProjectTimeSettings $settings)
    {
    }

    /**
     * @throws TimeRefused|WorkRefused
     */
    public function set(SetProjectHourlyRateInput $input): void
    {
        // Who may, and of which project, before the values are read.
        $this->settings->ownHourlyRate($input->projectId);
        $this->settings->setHourlyRate($input->projectId, $this->rate($input->amount, $input->currency));
    }

    /**
     * @throws TimeRefused amount_invalid, currency_unknown
     */
    private function rate(?string $amount, ?string $currency): ?Money
    {
        if (null === $amount) {
            return null;
        }
        $code = Currency::tryFrom($currency) ?? throw new TimeRefused('currency_unknown');
        $value = trim($amount);
        if (1 !== preg_match('/^[0-9]{1,13}(\.[0-9]{1,2})?\z/', $value)) {
            throw new TimeRefused('amount_invalid');
        }

        return Money::of($value, $code);
    }
}
