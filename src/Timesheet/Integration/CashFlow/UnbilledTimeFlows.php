<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Timesheet\Integration\CashFlow;

use Foresi\CashFlow\Contract\FlowCategory;
use Foresi\CashFlow\Contract\FlowCertainty;
use Foresi\CashFlow\Contract\FlowDirection;
use Foresi\CashFlow\Contract\FlowSubject;
use Foresi\CashFlow\Contract\UndatedFlow;
use Foresi\CashFlow\Contract\UndatedFlowSource;
use Foresi\Identity\Application\ApiTokenContext;
use Foresi\Identity\Application\ApiTokenGrant;
use Foresi\Identity\Application\OwnerCheck;
use Foresi\Identity\Domain\ApiScope;
use Foresi\Timesheet\Application\TimeReportFilter;
use Foresi\Timesheet\Application\UnbilledTime;
use Symfony\Component\Routing\Exception\RouteNotFoundException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Billable time logged and not invoiced yet, as money the firm will invoice
 * (ADR 0057): one undated flow per project and currency, its value at the
 * rates invoicing would take now, money in, revenue, certainty work, the
 * client as the counterparty. Nobody said when it will be invoiced, so it has
 * no day and is in no balance (D1), until it is invoiced: then the entries
 * leave this source and the invoice is counted as a document.
 *
 * The amounts tell the rates, which only an owner sees: anyone else, and a
 * token without hourly_rates:read, reads the total of the source only.
 */
final readonly class UnbilledTimeFlows implements UndatedFlowSource
{
    public const string KEY = 'timesheet.unbilled_time';
    public const string SUBJECT = 'project_unbilled_time';
    /** The REST read of the unbilled time, which the billing of time gives when Invoicing is installed. */
    private const string API_ROUTE = 'api_v1_time_entries_unbilled';

    public function __construct(
        private UnbilledTime $unbilled,
        private OwnerCheck $owner,
        private ApiTokenContext $tokens,
        private UrlGeneratorInterface $urls,
    ) {
    }

    public function key(): string
    {
        return self::KEY;
    }

    public function mayReadDetails(): bool
    {
        $grant = $this->tokens->grant();

        return $this->owner->isOwner() && (!$grant instanceof ApiTokenGrant || $grant->allows(ApiScope::of('hourly_rates', false)));
    }

    /**
     * None: nobody has said when the time will be invoiced.
     */
    public function flows(\DateTimeImmutable $from, \DateTimeImmutable $to, \DateTimeImmutable $today): iterable
    {
        return [];
    }

    public function undatedFlows(\DateTimeImmutable $today): iterable
    {
        foreach ($this->unbilled->byProject(new TimeReportFilter(null, null)) as $project) {
            foreach ($project->value->amounts as $amount) {
                if ($amount->isZero()) {
                    continue;
                }
                yield new UndatedFlow(
                    self::KEY,
                    new FlowSubject(self::SUBJECT, $project->projectId, $this->url($project->projectId), $project->projectName),
                    FlowDirection::In,
                    $amount,
                    FlowCategory::Revenue,
                    FlowCertainty::Work,
                    $project->projectName,
                    $project->clientId,
                );
            }
        }
    }

    private function url(string $projectId): ?string
    {
        try {
            return $this->urls->generate(self::API_ROUTE, ['project_id' => $projectId], UrlGeneratorInterface::ABSOLUTE_PATH);
        } catch (RouteNotFoundException) {
            return null;
        }
    }
}
