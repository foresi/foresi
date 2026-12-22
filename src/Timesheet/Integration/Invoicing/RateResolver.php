<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Timesheet\Integration\Invoicing;

use Foresi\Identity\Application\People;
use Foresi\Identity\Domain\Membership;
use Foresi\Invoicing\Contract\InvoicingDefaults;
use Foresi\Invoicing\Contract\PartyInvoicingDefaults;
use Foresi\Shared\Domain\Id;
use Foresi\Shared\Domain\Money;
use Foresi\Timesheet\Application\PersonRateStore;
use Foresi\Timesheet\Application\ProjectTimeSettingStore;
use Foresi\Timesheet\Contract\ProjectRateSource;
use Foresi\Timesheet\Domain\PersonRate;
use Foresi\Timesheet\Domain\ProjectTimeSetting;
use Foresi\Work\Contract\ProjectRef;
use Foresi\Work\Contract\RecordedWork;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * The hourly rate of time a person worked on a project, when a firm invoices
 * it: the rate a module sets for the project (ProjectRateSource, such as the
 * hourly deal line it is linked to); else the project's own rate; else the rate
 * among its client's invoicing defaults; else the person's rate. With none
 * of them, as for an internal project of a person without a rate, there is none.
 *
 * It reads what is stored now; an invoice keeps the rate it took, so a change
 * here never reaches time already invoiced. The project is read without the
 * sharing rules of Work: a rate is no view of the project, and only an owner
 * ever sees one.
 */
final readonly class RateResolver
{
    /**
     * @param iterable<ProjectRateSource> $sources asked in turn
     */
    public function __construct(
        private RecordedWork $projects,
        private People $people,
        private ProjectTimeSettingStore $settings,
        private PartyInvoicingDefaults $partyDefaults,
        private PersonRateStore $personRates,
        #[AutowireIterator(ProjectRateSource::TAG)]
        private iterable $sources = [],
    ) {
    }

    /**
     * @throws UnknownRateTarget for a project or a membership the organisation does not have
     */
    public function resolve(string $projectId, string $membershipId): ?ResolvedRate
    {
        $project = $this->projects->find($projectId);
        if (!$project instanceof ProjectRef) {
            throw new UnknownRateTarget('Unknown project.');
        }
        $membership = Id::isValid($membershipId) ? $this->people->membership($membershipId) : null;
        if (!$membership instanceof Membership) {
            throw new UnknownRateTarget('Unknown membership.');
        }
        $client = $project->client()?->id();

        return $this->projectRate($project, $this->settings->setting($project), null === $client ? null : $this->partyDefaults->of($client))
            ?? $this->personRate($this->personRates->of($membershipId));
    }

    /**
     * The rates of the time of many people on many projects, with a few reads
     * whatever their number, as the value of unbilled time needs them.
     *
     * @param array<string, list<string>> $people the membership ids by project id
     *
     * @return array<string, array<string, ResolvedRate>> by project id and membership id; a pair without a rate, or with a project or membership the organisation does not have, is missing
     */
    public function resolveMany(array $people): array
    {
        $projects = $this->projects->findMany(array_map(strval(...), array_keys($people)));
        $membershipIds = array_values(array_unique(array_merge(...array_values($people))));
        $memberships = $this->people->memberships($membershipIds);
        $personRates = $this->personRates->ofMany($membershipIds);
        $settings = $this->settings->settingsOf(array_values($projects));
        $clients = [];
        foreach ($projects as $project) {
            $client = $project->client()?->id();
            if (null !== $client) {
                $clients[$client] = $client;
            }
        }
        $clients = array_values($clients);
        $defaults = [] === $clients ? [] : $this->partyDefaults->ofParties($clients);
        $rates = [];
        foreach ($projects as $projectId => $project) {
            $client = $project->client()?->id();
            $projectRate = $this->projectRate($project, $settings[$projectId] ?? null, null === $client ? null : $defaults[$client] ?? null);
            foreach ($people[$projectId] as $membershipId) {
                $membership = $memberships[$membershipId] ?? null;
                $rate = $membership instanceof Membership ? $projectRate ?? $this->personRate($personRates[$membershipId] ?? null) : null;
                if ($rate instanceof ResolvedRate) {
                    $rates[$projectId][$membershipId] = $rate;
                }
            }
        }

        return $rates;
    }

    /**
     * The rates of projects whoever works on them, as the value of a budget's
     * hours nobody has logged needs them: the levels of the project, never a person's.
     *
     * @param list<string> $projectIds
     *
     * @return array<string, ResolvedRate> by project id; a project without a rate, or unknown, is missing
     */
    public function resolveProjects(array $projectIds): array
    {
        if ([] === $projectIds) {
            return [];
        }
        $projects = $this->projects->findMany($projectIds);
        $settings = $this->settings->settingsOf(array_values($projects));
        $clients = [];
        foreach ($projects as $project) {
            $client = $project->client()?->id();
            if (null !== $client) {
                $clients[$client] = $client;
            }
        }
        $defaults = [] === $clients ? [] : $this->partyDefaults->ofParties(array_values($clients));
        $rates = [];
        foreach ($projects as $projectId => $project) {
            $client = $project->client()?->id();
            $rate = $this->projectRate($project, $settings[$projectId] ?? null, null === $client ? null : $defaults[$client] ?? null);
            if ($rate instanceof ResolvedRate) {
                $rates[$projectId] = $rate;
            }
        }

        return $rates;
    }

    /**
     * The rate of the project, whoever worked: its deal line's, else its own, else its client's.
     */
    private function projectRate(ProjectRef $project, ?ProjectTimeSetting $setting, ?InvoicingDefaults $clientDefaults): ?ResolvedRate
    {
        foreach ($this->sources as $source) {
            $rate = $source->rateFor($project->id());
            if ($rate instanceof Money) {
                return new ResolvedRate($rate, RateSource::DealLine);
            }
        }
        $rate = $setting?->hourlyRate();
        if ($rate instanceof Money) {
            return new ResolvedRate($rate, RateSource::Project);
        }
        $rate = $clientDefaults?->hourlyRate();

        return $rate instanceof Money ? new ResolvedRate($rate, RateSource::Client) : null;
    }

    private function personRate(?PersonRate $rate): ?ResolvedRate
    {
        return $rate instanceof PersonRate ? new ResolvedRate($rate->rate(), RateSource::Person) : null;
    }
}
