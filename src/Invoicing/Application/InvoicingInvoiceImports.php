<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Invoicing\Application;

use Foresi\Invoicing\Contract\Deductible;
use Foresi\Invoicing\Contract\DocumentKind;
use Foresi\Invoicing\Contract\DocumentLanguage;
use Foresi\Invoicing\Contract\ImportedDocumentInput;
use Foresi\Invoicing\Contract\ImportedDocumentResult;
use Foresi\Invoicing\Contract\ImportedPaymentInput;
use Foresi\Invoicing\Contract\ImportedPaymentResult;
use Foresi\Invoicing\Contract\ImportedRecurring;
use Foresi\Invoicing\Contract\InvoiceImports;
use Foresi\Invoicing\Contract\RecurringHistory;
use Foresi\Invoicing\Contract\RecurringInput;
use Foresi\Invoicing\Contract\SeriesFormat;
use Foresi\Invoicing\Contract\SeriesSummary;
use Foresi\Invoicing\Contract\UnknownRecurringInvoice;
use Foresi\Invoicing\Domain\RecurringInvoice;
use Foresi\Invoicing\Domain\Series;
use Foresi\Shared\Domain\Schedule\Recurrence;

/**
 * Invoicing's side of an import from another system: each step is one of
 * Invoicing's own use cases.
 */
final readonly class InvoicingInvoiceImports implements InvoiceImports
{
    public function __construct(
        private ImportIssuedDocument $documents,
        private ImportPayment $payments,
        private UndoImportedDocuments $undo,
        private DeductibleAdvances $deductible,
        private InvoiceStore $store,
        private ReminderSettings $reminders,
        private SeriesCatalog $catalog,
        private NumberCounter $counter,
        private SaveRecurringInvoice $save,
        private RecurringPreview $preview,
        private RecurringInvoices $templates,
    ) {
    }

    public function document(ImportedDocumentInput $import): ImportedDocumentResult
    {
        return $this->documents->import($import);
    }

    public function payment(ImportedPaymentInput $import): ImportedPaymentResult
    {
        return $this->payments->import($import);
    }

    public function undo(string $runId, ?callable $along = null): array
    {
        return $this->undo->undo($runId, $along);
    }

    /**
     * @return list<Deductible>
     */
    public function deductible(string $customerId, DocumentLanguage $language): array
    {
        return $this->deductible->for($customerId, null, $language);
    }

    public function kindOfNumber(string $key): ?DocumentKind
    {
        return $this->store->kindOfNumber($key);
    }

    public function remindFrom(\DateTimeImmutable $day): void
    {
        $settings = $this->reminders->get();
        $settings->remindFrom($day);
        $this->reminders->save($settings);
    }

    public function series(?DocumentKind $kind = null): array
    {
        return array_map(self::summary(...), $this->catalog->all($kind));
    }

    public function everySeries(): array
    {
        return array_map(self::summary(...), $this->catalog->every());
    }

    public function oneSeries(string $id): SeriesSummary
    {
        return self::summary($this->catalog->get($id));
    }

    public function addSeries(string $name, SeriesFormat $format, DocumentKind $kind): string
    {
        $series = new Series($name, $format, $kind);
        $this->catalog->store($series);

        return $series->id();
    }

    public function makeSeriesDefault(string $id): void
    {
        $this->catalog->makeDefault($this->catalog->get($id));
    }

    public function advanceSeries(string $id, \DateTimeImmutable $date, int $sequence): void
    {
        $this->counter->advanceTo($this->catalog->get($id), $date, $sequence);
    }

    public function peekSeries(string $id, \DateTimeImmutable $date): string
    {
        return $this->counter->peek($this->catalog->get($id), $date);
    }

    public function recurring(RecurringInput $input, RecurringHistory $history): ImportedRecurring
    {
        $saved = $this->save->import($input, $history);

        return new ImportedRecurring($saved->id(), $saved->state()->value);
    }

    public function previewRecurring(RecurringInput $input, int $issued, \DateTimeImmutable $today): array
    {
        return $this->preview->next($input, $issued, $today);
    }

    public function occurrenceAfter(Recurrence $recurrence, int $issued, ?\DateTimeImmutable $lastOccurrence, ?\DateTimeImmutable $restartedOn = null): ?\DateTimeImmutable
    {
        return RecurringInvoice::occurrenceAfter($recurrence, $issued, $lastOccurrence, $restartedOn);
    }

    public function forgetRecurring(string $id): bool
    {
        try {
            $template = $this->templates->get($id);
        } catch (UnknownRecurringInvoice) {
            return true;
        }
        if (!$template->isUntouchedImport()) {
            return false;
        }
        $this->templates->remove($template);

        return true;
    }

    private static function summary(Series $series): SeriesSummary
    {
        return new SeriesSummary($series->id(), $series->name(), $series->format(), $series->kind(), $series->isDefault());
    }
}
