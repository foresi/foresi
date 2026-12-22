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
use Foresi\Shared\Domain\Money;
use Foresi\Timesheet\Application\RemainingBudget;
use Foresi\Timesheet\Application\RemainingBudgets;
use Foresi\Timesheet\Infrastructure\Api\ProjectBudgetListController;
use Symfony\Component\Routing\Exception\RouteNotFoundException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * The hours left of the projects' budgets, approved and not logged yet, as
 * money the firm will invoice once the work is done (ADR 0067): a flow per
 * project, its hours left at the rate invoicing would take now for the
 * project (its hourly deal line, its own or its client's), money in, revenue,
 * certainty budget, the client as the counterparty. A project over budget,
 * without a rate or archived gives none.
 *
 * Nothing gives the work a day, so the flows are under No date, outside every
 * balance (D1 of ADR 0057). Time logged on a project uses its budget at once,
 * so it leaves this source the moment it becomes unbilled time; nothing is
 * counted twice with it or with the invoice that bills it.
 *
 * The amounts tell the rates, which only an owner sees: anyone else, and a
 * token without hourly_rates:read, reads the total of the source only.
 */
final readonly class RemainingBudgetFlows implements UndatedFlowSource
{
    public const string KEY = 'timesheet.remaining_budget';
    public const string SUBJECT = 'project_remaining_budget';

    public function __construct(
        private RemainingBudgets $budgets,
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
     * Work not done has no day: no dated flows.
     */
    public function flows(\DateTimeImmutable $from, \DateTimeImmutable $to, \DateTimeImmutable $today): iterable
    {
        return [];
    }

    public function undatedFlows(\DateTimeImmutable $today): iterable
    {
        foreach ($this->budgets->all(true) as $budget) {
            $amount = $budget->leftAmount();
            if ($budget->archived || !$amount instanceof Money || $amount->isZero()) {
                continue;
            }
            yield new UndatedFlow(self::KEY, $this->subject($budget), FlowDirection::In, $amount, FlowCategory::Revenue, FlowCertainty::Budget, $budget->projectName, $budget->clientId);
        }
    }

    private function subject(RemainingBudget $budget): FlowSubject
    {
        return new FlowSubject(self::SUBJECT, $budget->projectId, $this->url($budget->projectId), $budget->projectName);
    }

    private function url(string $projectId): ?string
    {
        try {
            return $this->urls->generate(ProjectBudgetListController::ROUTE, ['project_id' => $projectId], UrlGeneratorInterface::ABSOLUTE_PATH);
        } catch (RouteNotFoundException) {
            return null;
        }
    }
}
