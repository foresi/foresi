<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Deals\Integration\Timesheet;

use Foresi\Deals\Application\SalesStore;
use Foresi\Deals\Domain\Deal;
use Foresi\Deals\Domain\DealStatus;
use Foresi\Shared\Domain\Money;
use Foresi\Timesheet\Contract\ProjectRateSource;
use Symfony\Contracts\Service\ResetInterface;

/**
 * The rate of the hourly deal line a project is linked to, which Timesheet asks
 * before the project's own rate. An open or a won deal gives it, so time logged
 * while the deal is still negotiated takes the rate offered; a lost deal or one
 * in the trash gives none, and the time falls back to the project's rate.
 *
 * Timesheet asks for each project whose time it values, so the rates of all
 * linked lines are read at the first question, in two reads, and kept for
 * the request (reset between requests and messages).
 */
final class DealLineRates implements ProjectRateSource, ResetInterface
{
    /** @var array<string, Money>|null by project id; null until read */
    private ?array $rates = null;

    public function __construct(private readonly SalesStore $store)
    {
    }

    public function rateFor(string $projectId): ?Money
    {
        $this->rates ??= $this->read();

        return $this->rates[$projectId] ?? null;
    }

    public function reset(): void
    {
        $this->rates = null;
    }

    /**
     * @return array<string, Money>
     */
    private function read(): array
    {
        $lines = [];
        $dealIds = [];
        // Only an hourly line takes a project (project_only_on_time_based).
        foreach ($this->store->linesWithProjects() as $line) {
            $lines[] = $line;
            $dealIds[] = $line->dealId();
        }
        $deals = [] === $dealIds ? [] : $this->store->dealsById($dealIds);
        $rates = [];
        foreach ($lines as $line) {
            $deal = $deals[$line->dealId()] ?? null;
            $rate = $line->unitPrice();
            if ($rate instanceof Money && $deal instanceof Deal && !$deal->isTrashed() && DealStatus::Lost !== $deal->status()) {
                $rates[(string) $line->projectId()] = $rate;
            }
        }

        return $rates;
    }
}
