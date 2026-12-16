<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Invoicing\Contract;

use Foresi\Shared\Domain\Schedule\Recurrence;

/**
 * What a module that brings invoices over from another system does in Invoicing
 * (since module API 4.0): issued documents and their payments as they were, the
 * number series they were numbered in, recurring invoices with what they already
 * issued, and taking one run of it all back.
 */
interface InvoiceImports
{
    /** For how many days after an import its documents can be taken back. */
    public const int UNDO_DAYS = 30;

    /** The longest name of a number series. */
    public const int SERIES_NAME_LENGTH = 100;

    /** The longest name of a recurring invoice. */
    public const int RECURRING_NAME_LENGTH = 120;

    /**
     * Records an issued document as it was, with its own number and totals.
     */
    public function document(ImportedDocumentInput $import): ImportedDocumentResult;

    /**
     * Records a payment of an imported document.
     */
    public function payment(ImportedPaymentInput $import): ImportedPaymentResult;

    /**
     * Takes back what the run brought, in one transaction with what the importer
     * takes back of its own, done by $along.
     *
     * @param (callable(): list<UndoBlocker>)|null $along
     *
     * @return list<UndoBlocker> empty when it was taken back; otherwise nothing changed
     */
    public function undo(string $runId, ?callable $along = null): array;

    /**
     * What the customer's paid advances and tax documents still leave to deduct,
     * each with its deduction lines.
     *
     * @return list<Deductible>
     */
    public function deductible(string $customerId, DocumentLanguage $language): array;

    /**
     * The kind of the document numbered so already, null for a number not used.
     *
     * @param string $key the NumberKey of the number
     */
    public function kindOfNumber(string $key): ?DocumentKind;

    /**
     * Payment reminders start with documents due from this day on, so what was
     * imported overdue is not reminded at once.
     */
    public function remindFrom(\DateTimeImmutable $day): void;

    /**
     * The number series, of one kind of document or of all of them.
     *
     * @return list<SeriesSummary>
     */
    public function series(?DocumentKind $kind = null): array;

    /**
     * Every number series, archived ones included.
     *
     * @return list<SeriesSummary>
     */
    public function everySeries(): array;

    public function oneSeries(string $id): SeriesSummary;

    /**
     * Adds a number series and gives its id.
     */
    public function addSeries(string $name, SeriesFormat $format, DocumentKind $kind): string;

    public function makeSeriesDefault(string $id): void;

    /**
     * Moves the counter of a series on, so its next number follows $sequence.
     */
    public function advanceSeries(string $id, \DateTimeImmutable $date, int $sequence): void;

    /** The number the series gives next on the day, without taking it. */
    public function peekSeries(string $id, \DateTimeImmutable $date): string;

    /**
     * Records a recurring invoice with what it issued before.
     *
     * @throws RecurringRefused when the invoice it would issue is not valid
     */
    public function recurring(RecurringInput $input, RecurringHistory $history): ImportedRecurring;

    /**
     * The next occurrences a recurring invoice would issue.
     *
     * @return list<PreviewRow>
     */
    public function previewRecurring(RecurringInput $input, int $issued, \DateTimeImmutable $today): array;

    /**
     * The occurrence a recurring invoice issues after the ones it issued, null when it ends.
     */
    public function occurrenceAfter(Recurrence $recurrence, int $issued, ?\DateTimeImmutable $lastOccurrence, ?\DateTimeImmutable $restartedOn = null): ?\DateTimeImmutable;

    /**
     * Removes an imported recurring invoice nobody changed since. False when it
     * was changed, so it stays; true when it is gone, or never was.
     */
    public function forgetRecurring(string $id): bool;
}
