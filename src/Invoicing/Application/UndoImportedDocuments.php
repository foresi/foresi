<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Invoicing\Application;

use Foresi\Invoicing\Contract\InvoiceImports;
use Foresi\Invoicing\Contract\UndoBlocker;
use Foresi\Invoicing\Domain\Invoice;
use Foresi\Invoicing\Domain\Payment;
use Foresi\Shared\Application\ConflictRetry;
use Foresi\Shared\Application\TransactionalWork;
use Psr\Clock\ClockInterface;

/**
 * Takes back the documents and payments one import brought, all of them or none:
 * for 30 days, and only while nothing done here since stands on any of them. Any
 * change of a document counts, as the version of an imported document stays that
 * of the import until one; so does an export for the accountant from here, or a
 * payment, a send or a document that corrects, taxes or deducts it, unless the
 * same import brought it too. A payment cancelled here, or taxed by a document
 * issued here, keeps the run as well.
 *
 * What the run's invoices deducted is given up first, so an advance of an earlier
 * run is deductible again; the payments go with their allocations.
 *
 * The documents are deleted for good, delivered ones too, which the trash never
 * takes: they were not issued here, so nothing of the firm's numbering is given up.
 * The audit log keeps every deleted row. The counter a typed number advanced stays.
 */
final readonly class UndoImportedDocuments
{
    public const int DAYS = InvoiceImports::UNDO_DAYS;

    public function __construct(
        private ImportedDocuments $imported,
        private OriginalDocuments $originals,
        private TransactionalWork $work,
        private ConflictRetry $retry,
        private ClockInterface $clock,
        private AdvanceDocuments $advances,
    ) {
    }

    /**
     * @param (callable(): list<UndoBlocker>)|null $along what else the undo takes back, in the same
     *                                                    transaction once the documents are gone: blockers
     *                                                    it answers, or a failure it throws, keep all of them
     *
     * @return list<UndoBlocker> empty when the run was taken back; otherwise nothing changed
     */
    public function undo(string $runId, ?callable $along = null): array
    {
        $removed = [];
        try {
            // Not an arrow function: it would take $removed by value.
            $blockers = $this->retry->run(function () use ($runId, $along, &$removed): array {
                return $this->work->run(function () use ($runId, $along, &$removed): array {
                    $removed = [];
                    $invoices = $this->imported->ofRun($runId);
                    $payments = $this->imported->paymentsOfRun($runId);
                    $blockers = [...array_merge(...array_map($this->blockersOf(...), $invoices)), ...array_merge(...array_map($this->paymentBlockersOf(...), $payments))];
                    if ([] !== $blockers) {
                        return $blockers;
                    }
                    foreach ($invoices as $invoice) {
                        $this->advances->releaseDeductions($invoice->id(), []);
                    }
                    foreach ($invoices as $invoice) {
                        $removed[] = $invoice->id();
                        $this->imported->remove($invoice);
                    }
                    foreach ($payments as $payment) {
                        $this->imported->removePayment($payment);
                    }
                    $blockers = null === $along ? [] : $along();
                    if ([] !== $blockers) {
                        throw new UndoRefused($blockers);
                    }

                    return [];
                });
            });
        } catch (UndoRefused $refused) {
            return $refused->blockers;
        }
        // The files go once the rows are gone for good.
        foreach ($removed as $id) {
            $this->originals->remove($id);
        }

        return $blockers;
    }

    /**
     * @return list<UndoBlocker>
     */
    private function blockersOf(Invoice $invoice): array
    {
        // A run holds imported documents only.
        $importedAt = $invoice->importedAt();
        \assert($importedAt instanceof \DateTimeImmutable);
        $reasons = $this->imported->dependents($invoice);
        if ($importedAt->modify('+'.self::DAYS.' days') < $this->clock->now()) {
            $reasons[] = UndoBlocker::EXPIRED;
        }
        if (1 !== $invoice->version()) {
            $reasons[] = UndoBlocker::CHANGED;
        }
        if ($invoice->exportedAt() instanceof \DateTimeImmutable && $invoice->exportedAt() > $importedAt) {
            $reasons[] = UndoBlocker::EXPORTED;
        }

        return array_map(static fn (string $reason): UndoBlocker => new UndoBlocker($invoice->id(), $invoice->number(), $reason), $reasons);
    }

    /**
     * @return list<UndoBlocker>
     */
    private function paymentBlockersOf(Payment $payment): array
    {
        // A run holds imported payments only.
        $importedAt = $payment->importedAt();
        \assert($importedAt instanceof \DateTimeImmutable);
        $reasons = $this->imported->paymentDependents($payment);
        if ($importedAt->modify('+'.self::DAYS.' days') < $this->clock->now()) {
            $reasons[] = UndoBlocker::EXPIRED;
        }
        if ($payment->isCancelled()) {
            $reasons[] = UndoBlocker::CANCELLED;
        }

        return array_map(static fn (string $reason): UndoBlocker => UndoBlocker::ofPayment($payment->id(), $reason), $reasons);
    }
}
