<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Timesheet\Integration\Invoicing\Api;

use Foresi\Identity\Application\OwnerCheck;
use Foresi\Shared\Application\Api\ScopeGuard;
use Foresi\Shared\Domain\Id;
use Foresi\Shared\Infrastructure\Api\JsonValues;
use Foresi\Shared\Infrastructure\Operation\InvalidInput;
use Foresi\Timesheet\Application\BillableHours;
use Foresi\Timesheet\Application\TimeReportFilter;
use Foresi\Timesheet\Application\UnbilledProject;
use Foresi\Timesheet\Application\UnbilledTime;
use Foresi\Timesheet\Application\UnbilledValue;
use Foresi\Timesheet\Integration\Invoicing\TimeInvoicingRefused;

/**
 * The time waiting to be invoiced, by project, with what it is worth (ADR
 * 0057), as GET /api/v1/time-entries/unbilled and foresi_list_unbilled_time
 * answer it. It shows rates, so only an owner reads it, with the scopes of the
 * preview of an invoice of time but invoices:read.
 */
final readonly class UnbilledTimeApi
{
    public const array SCOPES = ['time_entries:read', 'hourly_rates:read'];

    public function __construct(
        private UnbilledTime $unbilled,
        private OwnerCheck $owner,
        private ScopeGuard $scopes,
    ) {
    }

    /**
     * @return array<string, mixed>
     *
     * @throws TimeInvoicingRefused for anyone but an owner
     * @throws InvalidInput         for an id or a day that cannot be read
     */
    public function of(?string $clientId, ?string $projectId, ?string $until): array
    {
        foreach (self::SCOPES as $scope) {
            $this->scopes->require($scope);
        }
        if (!$this->owner->isOwner()) {
            throw new TimeInvoicingRefused('not_allowed');
        }
        foreach (['client_id' => $clientId, 'project_id' => $projectId] as $wire => $id) {
            if (null !== $id && !Id::isValid($id)) {
                throw new InvalidInput($wire, 'must be an id.');
            }
        }
        $projects = $this->unbilled->byProject(new TimeReportFilter(null, null === $until ? null : $this->day($until), $projectId, $clientId));
        $totals = [];
        foreach ($projects as $project) {
            foreach ($project->value->amounts as $code => $amount) {
                $totals[$code] = isset($totals[$code]) ? $totals[$code]->plus($amount) : $amount;
            }
        }
        ksort($totals);
        $minutes = array_sum(array_map(static fn (UnbilledProject $project): int => $project->value->minutes, $projects));
        $unrated = array_sum(array_map(static fn (UnbilledProject $project): int => $project->value->unratedMinutes, $projects));

        return [
            'projects' => array_map(fn (UnbilledProject $project): array => [
                'project_id' => $project->projectId,
                'project_name' => $project->projectName,
                'client_id' => $project->clientId,
                'client_name' => $project->clientName,
                'first_worked_on' => JsonValues::date($project->firstWorkedOn),
                'last_worked_on' => JsonValues::date($project->lastWorkedOn),
                ...$this->value($project->value),
            ], $projects),
            'total' => $this->value(new UnbilledValue($minutes, $unrated, $totals)),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function value(UnbilledValue $value): array
    {
        return [
            'minutes' => $value->minutes,
            'hours' => BillableHours::decimal($value->minutes),
            'unrated_minutes' => $value->unratedMinutes,
            'amounts' => array_values(array_map(JsonValues::money(...), $value->amounts)),
        ];
    }

    private function day(string $value): \DateTimeImmutable
    {
        $day = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        if (!$day instanceof \DateTimeImmutable || $day->format('Y-m-d') !== $value) {
            throw new InvalidInput('until', 'must be a day YYYY-MM-DD.');
        }

        return $day;
    }
}
