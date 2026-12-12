<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Invoicing\Infrastructure\Api;

use Foresi\Invoicing\Application\Api\InvoiceWrites;
use Foresi\Invoicing\Application\IssueProblem;
use Foresi\Invoicing\Application\IssueRefused;
use Foresi\Invoicing\Contract\BilledLine;
use Foresi\Invoicing\Contract\BilledWork;
use Foresi\Invoicing\Contract\BilledWorkDraft;
use Foresi\Invoicing\Contract\BilledWorkHeader;
use Foresi\Invoicing\Contract\BilledWorkInvoices;
use Foresi\Invoicing\Contract\BilledWorkRefused;
use Foresi\Invoicing\Infrastructure\Api\Operation\InvoiceAnswer;
use Foresi\Invoicing\Infrastructure\BilledWorkIssueOrigin;
use Foresi\Shared\Contract\Operation\OperationOutput;

/**
 * An invoice of billed work issued for another module's operation, answered as
 * POST /api/v1/invoices answers: the draft's lines are the invoice's, so each
 * line keeps the source the module gave it.
 */
final readonly class ApiBilledWorkInvoices implements BilledWorkInvoices
{
    public function __construct(private InvoiceWrites $writes, private InvoiceAnswer $answer)
    {
    }

    public function issue(BilledWork $work, string $reference, BilledWorkHeader $header): OperationOutput
    {
        return $this->answer->of(function () use ($work, $reference, $header): string {
            $draft = $work->draft($reference);
            if (!$draft instanceof BilledWorkDraft) {
                throw new IssueRefused([new IssueProblem('form', 'invoice.problem.billed_work_gone')]);
            }
            try {
                $origin = $work->origin($reference, array_map(static fn (BilledLine $line): string => $line->source, $draft->lines));
            } catch (BilledWorkRefused $refusal) {
                throw BilledWorkIssueOrigin::refused($refusal);
            }

            return $this->writes->createBilledWork($draft, $header, new BilledWorkIssueOrigin($origin));
        }, 'Issued the invoice %s.', created: true);
    }
}
