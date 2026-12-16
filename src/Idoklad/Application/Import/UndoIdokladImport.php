<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Idoklad\Application\Import;

use Foresi\Idoklad\Domain\IdokladImportRun;
use Foresi\Idoklad\Domain\IdokladResource;
use Foresi\Idoklad\Domain\ImportMode;
use Foresi\Invoicing\Contract\InvoiceImports;
use Foresi\Invoicing\Contract\UndoBlocker;
use Psr\Clock\ClockInterface;

/**
 * Takes back what an import run brought, for 30 days, in one transaction, all
 * or none: its documents and payments as Invoicing undoes them, its recurring
 * templates that nobody touched since, and the links of what went, so a later run brings
 * them again. A template edited, resumed or ended here stays, and so does its
 * link. Contacts and number series stay: other records may use them by now.
 */
final readonly class UndoIdokladImport
{
    /** Kept by an undo, with their links. */
    private const array KEPT = [IdokladResource::Contacts, IdokladResource::NumericSequences];

    public function __construct(
        private InvoiceImports $invoicing,
        private IdokladLinks $links,
        private IdokladImportRuns $runs,
        private ClockInterface $clock,
    ) {
    }

    /**
     * Whether the run brought something that may still be taken back.
     */
    public static function isUndoable(IdokladImportRun $run, \DateTimeImmutable $now): bool
    {
        return ImportMode::Run === $run->mode()
            && $run->finishedAt() instanceof \DateTimeImmutable
            && null === $run->error()
            && !$run->undoneAt() instanceof \DateTimeImmutable
            && $run->startedAt()->modify('+'.InvoiceImports::UNDO_DAYS.' days') >= $now;
    }

    /**
     * @return list<UndoBlocker> empty when the run was taken back; otherwise nothing changed
     *
     * @throws \DomainException for a run that cannot be undone
     */
    public function undo(IdokladImportRun $run): array
    {
        if (!self::isUndoable($run, $this->now())) {
            throw new \DomainException('Only a run of the last 30 days that brought something and was not undone can be undone.');
        }
        $runId = $run->id();

        // One transaction: a template that fails keeps the documents and payments too.
        return $this->invoicing->undo($runId, function () use ($runId): array {
            foreach ($this->links->ofRun($runId) as $link) {
                if (\in_array($link->resource(), self::KEPT, true)) {
                    continue;
                }
                // A template somebody changed since stays, with its link.
                if (IdokladResource::RecurringInvoices === $link->resource() && !$this->invoicing->forgetRecurring($link->targetId())) {
                    continue;
                }
                $this->links->remove($link);
            }
            $this->runs->find($runId)?->markUndone($this->now());

            return [];
        });
    }

    private function now(): \DateTimeImmutable
    {
        return \DateTimeImmutable::createFromInterface($this->clock->now());
    }
}
