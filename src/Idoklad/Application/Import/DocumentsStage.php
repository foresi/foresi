<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Idoklad\Application\Import;

use Foresi\Idoklad\Application\IdokladFiles;
use Foresi\Idoklad\Application\IdokladFileUnreadable;
use Foresi\Idoklad\Domain\IdokladRecord;
use Foresi\Idoklad\Domain\IdokladResource;
use Foresi\Idoklad\Domain\ImportOutcome;
use Foresi\Invoicing\Application\Deductible;
use Foresi\Invoicing\Application\DeductibleAdvances;
use Foresi\Invoicing\Application\ImportedDocumentInput;
use Foresi\Invoicing\Application\ImportedTotals;
use Foresi\Invoicing\Application\ImportIssuedDocument;
use Foresi\Invoicing\Application\ImportOutcome as DocumentOutcome;
use Foresi\Invoicing\Application\InvoiceInput;
use Foresi\Invoicing\Application\InvoiceStore;
use Foresi\Invoicing\Application\InvoicingCountries;
use Foresi\Invoicing\Application\IssueProblem;
use Foresi\Invoicing\Application\LineInput;
use Foresi\Invoicing\Application\SeriesCatalog;
use Foresi\Invoicing\Contract\DocumentKind;
use Foresi\Invoicing\Contract\DocumentLanguage;
use Foresi\Invoicing\Contract\DocumentParty;
use Foresi\Invoicing\Contract\InvoicingCountry;
use Foresi\Invoicing\Contract\PaymentMethod;
use Foresi\Invoicing\Contract\Percent;
use Foresi\Invoicing\Contract\PriceType;
use Foresi\Invoicing\Contract\Quantity;
use Foresi\Invoicing\Contract\TaxTreatment;
use Foresi\Invoicing\Contract\TotalRounding;
use Foresi\Invoicing\Contract\VatRateKind;
use Foresi\Invoicing\Contract\VatRegime;
use Foresi\Invoicing\Domain\InvalidSeriesFormat;
use Foresi\Invoicing\Domain\NumberKey;
use Foresi\Invoicing\Domain\Series;
use Foresi\Invoicing\Domain\SeriesFormat;
use Foresi\Party\Application\InstanceFirm;
use Foresi\Party\Domain\Address;
use Foresi\Shared\Contract\Language\Languages;
use Foresi\Shared\Domain\Countries;
use Foresi\Shared\Domain\Currency;
use Foresi\Shared\Domain\Money;

/**
 * Issued invoices and proforma invoices as imported invoices and advance
 * invoices, in the order of their numbers, so each series counts on from them.
 * A document keeps what iDoklad printed: the purchaser and the firm as they
 * were on it, its regime, its rounding item as the rounding of the total, its
 * marks of being sent and exported, and its PDF. Only documents in the home
 * currency are imported for now; credit notes are reported, not imported.
 *
 * Tax documents on payment and invoices that deduct advances follow payments:
 * the payments stage imports them through taxDocuments() and finalInvoices(),
 * once what they tax or deduct is there. A tax document names its payment and
 * its advance and takes the place of the one Foresi would issue on the payment;
 * an invoice deducts, with Foresi's deduction lines, what its customer may
 * deduct of each advance it accounts: the advance's tax documents, or the paid
 * advance itself when no VAT arose on it.
 *
 * Numbers are unique across the kinds, so a number another kind has is
 * refused with both kinds. A number no sequence of its type reads, in its year or
 * the next or the last one (a sequence of a year may run into the next), is of an
 * older shape: it goes to a series of that shape and kind, created once. The
 * history is imported as issued: a customer copy of a name without an address,
 * and a payer's document without the issuer's VAT ID, are kept with a note.
 */
final readonly class DocumentsStage implements ImportStage
{
    public const string KEY = 'documents';
    public const string SOURCE = 'idoklad';
    public const string SERIES_UNKNOWN = 'idoklad.import.documents.series_unknown';
    public const string CUSTOMER_NOT_LINKED = 'idoklad.import.documents.customer_not_linked';
    public const string CURRENCY_NOT_HOME = 'idoklad.import.documents.currency_not_home';
    public const string COUNTRY_UNKNOWN = 'idoklad.import.documents.country_unknown';
    public const string PAYMENT_OPTION_UNSUPPORTED = 'idoklad.import.documents.payment_option_unsupported';
    public const string LANGUAGE_UNSUPPORTED = 'idoklad.import.documents.language_unsupported';
    public const string ZERO_RATE_UNSUPPORTED = 'idoklad.import.documents.zero_rate_unsupported';
    public const string INVALID_VALUE = 'idoklad.import.documents.invalid_value';
    public const string PAYMENT_NOT_LINKED = 'idoklad.import.documents.payment_not_linked';
    public const string ADVANCE_NOT_LINKED = 'idoklad.import.documents.advance_not_linked';
    public const string ADVANCE_NOT_DEDUCTIBLE = 'idoklad.import.documents.advance_not_deductible';
    public const string CREDIT_NOTE_UNSUPPORTED = 'idoklad.import.documents.credit_note_unsupported';
    public const string PDF_UNREADABLE = 'idoklad.import.documents.pdf_unreadable';
    public const string NUMBER_USED_BY_OTHER_KIND = 'idoklad.import.documents.number_used_by_other_kind';
    public const string OLDER_NUMBERS = 'idoklad.import.documents.older_numbers';
    public const string CUSTOMER_ADDRESS_AS_ISSUED = 'idoklad.import.documents.customer_address_as_issued';
    public const string ISSUER_VAT_ID_AS_ISSUED = 'idoklad.import.documents.issuer_vat_id_as_issued';

    /** iDoklad's VAT rate types; Zero = 2 is a supply without VAT, which needs its VAT code. */
    private const array RATES = [0 => VatRateKind::Reduced, 1 => VatRateKind::Base, 3 => VatRateKind::SecondReduced];

    private const int RATE_ZERO = 2;

    private const array PRICE_TYPES = [0 => PriceType::WithVat, 1 => PriceType::WithoutVat, 2 => PriceType::BaseOnly];

    private const array LANGUAGES = [1 => DocumentLanguage::Czech, 3 => DocumentLanguage::English];

    /** Words in the name of a payment option, as Czech and English accounts name them. */
    public const array PAYMENT_WORDS = ['převod' => PaymentMethod::BankTransfer, 'transfer' => PaymentMethod::BankTransfer, 'hotov' => PaymentMethod::Cash, 'cash' => PaymentMethod::Cash, 'kart' => PaymentMethod::Card, 'card' => PaymentMethod::Card];

    /** The id no iDoklad record has, for a reference that is missing. */
    private const int NO_ID = 0;

    private const int ITEM_ORDINARY = 0;
    private const int ITEM_ROUND = 1;
    private const int ITEM_REDUCE = 2;
    private const int SENT_EMAIL = 8;
    private const int EXPORT_TO_ACCOUNTING = 11;

    public function __construct(
        private ImportIssuedDocument $import,
        private SeriesCatalog $catalog,
        private InvoicingCountries $countries,
        private IdokladFiles $files,
        private DeductibleAdvances $deductible,
        private InvoiceStore $store,
        private SeriesNames $names,
        private InstanceFirm $firm,
        private Languages $languages,
    ) {
    }

    public function key(): string
    {
        return self::KEY;
    }

    public function order(): int
    {
        return 300;
    }

    public function run(ImportContext $context): void
    {
        $country = $this->countries->for($this->firm->get()->address()->countryCode);
        foreach ([[IdokladResource::IssuedInvoices, DocumentKind::Invoice], [IdokladResource::ProformaInvoices, DocumentKind::Advance]] as [$resource, $kind]) {
            foreach ($this->inNumberOrder($context, $resource) as $record) {
                if ([] === $this->proformasOf($record->payload())) {
                    $this->document($context, $record, $kind, $country);
                }
            }
        }
        foreach ($context->records(IdokladResource::CreditNotes) as $record) {
            $context->report(self::KEY, $record->externalId(), ImportOutcome::Refused, reasons: [self::CREDIT_NOTE_UNSUPPORTED], values: ['resource' => IdokladResource::CreditNotes->value, 'document_number' => $this->text($record->payload()['DocumentNumber'] ?? null)]);
        }
    }

    /**
     * The tax documents on payment, once their payments are imported.
     */
    public function taxDocuments(ImportContext $context): void
    {
        $country = $this->countries->for($this->firm->get()->address()->countryCode);
        foreach ($this->inNumberOrder($context, IdokladResource::IssuedTaxDocuments) as $record) {
            $this->document($context, $record, DocumentKind::PaymentTaxDocument, $country);
        }
    }

    /**
     * The invoices that deduct advances, once the advances' tax documents are imported.
     */
    public function finalInvoices(ImportContext $context): void
    {
        $country = $this->countries->for($this->firm->get()->address()->countryCode);
        $taxDocuments = [];
        foreach ($context->records(IdokladResource::IssuedTaxDocuments) as $record) {
            $taxDocuments[$this->id($record->payload()['ProformaInvoiceId'] ?? null)][] = $context->linkedTo(IdokladResource::IssuedTaxDocuments, $record->externalId());
        }
        foreach ($this->inNumberOrder($context, IdokladResource::IssuedInvoices) as $record) {
            if ([] !== $this->proformasOf($record->payload())) {
                $this->document($context, $record, DocumentKind::Invoice, $country, $taxDocuments);
            }
        }
    }

    /**
     * The proformas an invoice accounts, by its list and by its deduction items.
     *
     * @param array<mixed> $payload
     *
     * @return array<int>
     */
    private function proformasOf(array $payload): array
    {
        $ids = \is_array($payload['ProformaInvoices'] ?? null) ? $payload['ProformaInvoices'] : [];
        foreach (\is_array($payload['Items'] ?? null) ? $payload['Items'] : [] as $item) {
            if (\is_array($item) && self::ITEM_REDUCE === ($item['ItemType'] ?? null)) {
                $ids[] = $item['InvoiceProformaId'] ?? null;
            }
        }

        return array_unique(array_filter($ids, \is_int(...)));
    }

    /**
     * By issue date, then number: a typed number moves its counter only forward.
     *
     * @return list<IdokladRecord>
     */
    private function inNumberOrder(ImportContext $context, IdokladResource $resource): array
    {
        $key = fn (IdokladRecord $record): string => substr($this->text($record->payload()['DateOfIssue'] ?? null), 0, 10).' '.$this->text($record->payload()['DocumentNumber'] ?? null);
        $records = [...$context->records($resource)];
        usort($records, static fn (IdokladRecord $a, IdokladRecord $b): int => strnatcmp($key($a), $key($b)));

        return $records;
    }

    /**
     * @param array<int, list<string|null>> $taxDocuments the imported tax documents by the iDoklad id of their proforma
     */
    private function document(ImportContext $context, IdokladRecord $record, DocumentKind $kind, InvoicingCountry $country, array $taxDocuments = []): void
    {
        $id = $record->externalId();
        $payload = DocumentKind::PaymentTaxDocument === $kind ? $this->taxDocumentPayload($context, $record->payload()) : $record->payload();
        $resource = $record->resource();
        $values = [
            'resource' => $resource->value,
            'document_number' => $this->text($payload['DocumentNumber'] ?? null),
            'sent_to_purchaser' => \is_int($payload['IsSentToPurchaser'] ?? null) ? $payload['IsSentToPurchaser'] : null,
        ];
        $linked = $context->linkedTo($resource, $id);
        if (null !== $linked) {
            $context->report(self::KEY, $id, ImportOutcome::AlreadyLinked, $linked, values: $values);

            return;
        }

        $reasons = [];
        $notes = [];
        $input = $this->input($context, $record, $payload, $kind, $country, $taxDocuments, $reasons, $values, $notes);
        if (!$input instanceof ImportedDocumentInput) {
            $context->report(self::KEY, $id, ImportOutcome::Refused, reasons: $reasons, values: $values);

            return;
        }
        $result = $this->import->import($input);
        // What Foresi priced it at, for the sums by year of a check.
        $computed = $result->computed instanceof ImportedTotals ? $this->totals('computed', $result->computed) : [];
        if (DocumentOutcome::Mismatch === $result->outcome) {
            $context->report(self::KEY, $id, ImportOutcome::Mismatch, values: $values + $this->totals('expected', $input->expected) + $computed);

            return;
        }
        if (null === $result->invoiceId) {
            $context->report(self::KEY, $id, ImportOutcome::Refused, reasons: array_values(array_unique(array_map(static fn (IssueProblem $problem): string => $problem->key, $result->problems))), values: $values);

            return;
        }
        // Imported before but no longer linked: the link is made again.
        $context->link($resource, $id, $result->invoiceId);
        $context->report(self::KEY, $id, DocumentOutcome::Imported === $result->outcome ? ImportOutcome::Created : ImportOutcome::Matched, $result->invoiceId, $notes, $values + $computed);
    }

    /**
     * A tax document as the lists of documents read: each item one of its total
     * with VAT, as Foresi prices the lines of a tax document on payment, which the
     * deduction of the document repeats with the sign turned; and what the
     * document leaves to its payment.
     *
     * @param array<mixed> $payload
     *
     * @return array<mixed>
     */
    private function taxDocumentPayload(ImportContext $context, array $payload): array
    {
        $payment = $context->record(IdokladResource::IssuedDocumentPayments, $this->id($payload['PaymentId'] ?? null))?->payload() ?? [];
        $items = [];
        foreach (\is_array($payload['Items'] ?? null) ? $payload['Items'] : [] as $item) {
            $prices = \is_array($item) && \is_array($item['Prices'] ?? null) ? $item['Prices'] : [];
            $items[] = ['Amount' => 1.0, 'ItemType' => self::ITEM_ORDINARY, 'PriceType' => 0, 'Prices' => ['UnitPrice' => $prices['TotalWithVat'] ?? null] + $prices] + (\is_array($item) ? $item : []);
        }

        return [
            'Items' => $items,
            'PaymentOptionId' => $payment['PaymentOptionId'] ?? null,
            'DateOfMaturity' => $payload['DateOfIssue'] ?? null,
            'IsSentToPurchaser' => $payload['IsSentToPartner'] ?? null,
        ] + $payload;
    }

    /**
     * @param array<mixed>                        $payload      the record's, or what a tax document reads as
     * @param array<int, list<string|null>>       $taxDocuments the imported tax documents by the iDoklad id of their proforma
     * @param list<string>                        $reasons      filled with why not, when null
     * @param array<string, int|string|bool|null> $values       filled with what explains it
     * @param list<string>                        $notes        filled with what was taken as issued
     */
    private function input(ImportContext $context, IdokladRecord $record, array $payload, DocumentKind $kind, InvoicingCountry $country, array $taxDocuments, array &$reasons, array &$values, array &$notes): ?ImportedDocumentInput
    {
        $items = array_filter(\is_array($payload['Items'] ?? null) ? $payload['Items'] : [], \is_array(...));
        $taxedPayment = DocumentKind::PaymentTaxDocument === $kind ? $context->linkedTo(IdokladResource::IssuedDocumentPayments, $this->id($payload['PaymentId'] ?? null)) : null;
        $taxedAdvance = DocumentKind::PaymentTaxDocument === $kind ? $context->linkedTo(IdokladResource::ProformaInvoices, $this->id($payload['ProformaInvoiceId'] ?? null)) : null;
        if (DocumentKind::PaymentTaxDocument === $kind && (null === $taxedPayment || null === $taxedAdvance)) {
            $reasons = [...null === $taxedPayment ? [self::PAYMENT_NOT_LINKED] : [], ...null === $taxedAdvance ? [self::ADVANCE_NOT_LINKED] : []];

            return null;
        }
        $currency = $this->code($context, IdokladResource::Currencies, $payload['CurrencyId'] ?? null);
        $home = $country->homeCurrency();
        if ($home->code() !== $currency) {
            $values['currency'] = $currency;
            $reasons[] = self::CURRENCY_NOT_HOME;

            return null;
        }

        $issueDate = $this->date($payload['DateOfIssue'] ?? null);
        $taxPoint = DocumentKind::Advance === $kind ? null : $this->date($payload['DateOfTaxing'] ?? null);
        $number = $this->text($payload['DocumentNumber'] ?? null);
        $older = null;
        $seriesId = $this->series($context, $record, $number, $issueDate, $taxPoint, $older);
        $customerId = $context->linkedTo(IdokladResource::Contacts, $this->id($payload['PartnerId'] ?? null));
        $customer = $this->party($context, $payload['PartnerAddress'] ?? null);
        $issuer = $this->party($context, $payload['MyAddress'] ?? null);
        $method = $this->paymentMethod($context, $payload['PaymentOptionId'] ?? null, $values);
        $language = \is_int($payload['ReportLanguage'] ?? null) ? self::LANGUAGES[$payload['ReportLanguage']] ?? null : null;
        $reasons = [
            ...null === $seriesId && !$older instanceof SeriesFormat ? [self::SERIES_UNKNOWN] : [],
            ...null === $customerId ? [self::CUSTOMER_NOT_LINKED] : [],
            ...$customer instanceof DocumentParty && $issuer instanceof DocumentParty ? [] : [self::COUNTRY_UNKNOWN],
            ...$method instanceof PaymentMethod ? [] : [self::PAYMENT_OPTION_UNSUPPORTED],
            ...$language instanceof DocumentLanguage ? [] : [self::LANGUAGE_UNSUPPORTED],
        ];
        $other = '' === NumberKey::of($number) ? null : $this->store->kindOfNumber(NumberKey::of($number));
        if ($other instanceof DocumentKind && $other !== $kind) {
            $reasons[] = self::NUMBER_USED_BY_OTHER_KIND;
            $values += ['kind' => $kind->value, 'other_kind' => $other->value];
        }
        // iDoklad's VatRegime (NonVatRegime = 0, VatRegime = 1) marks a tax document, and accounts
        // mark every document so, before the firm was a payer too: the day the run was given says it.
        $regime = $context->options->isPayerOn($taxPoint ?? $issueDate) ? VatRegime::Payer : VatRegime::NonPayer;
        $lines = [];
        $rounded = ['net' => 0, 'vat' => 0, 'gross' => 0];
        $expected = null;
        $pdf = null;
        try {
            foreach ($items as $item) {
                if (self::ITEM_REDUCE === ($item['ItemType'] ?? null)) {
                    continue;
                }
                $prices = \is_array($item['Prices'] ?? null) ? $item['Prices'] : [];
                if (self::ITEM_ROUND === ($item['ItemType'] ?? null)) {
                    $rounded = ['net' => $rounded['net'] + $this->minor($prices['TotalWithoutVat'] ?? 0), 'vat' => $rounded['vat'] + $this->minor($prices['TotalVat'] ?? 0), 'gross' => $rounded['gross'] + $this->minor($prices['TotalWithVat'] ?? 0)];

                    continue;
                }
                $line = $this->line($item, $prices, $regime, $home, $customer?->vatId);
                if ($line instanceof LineInput) {
                    $lines[] = $line;
                } else {
                    $reasons[] = self::ZERO_RATE_UNSUPPORTED;
                }
            }
            $totals = \is_array($payload['Prices'] ?? null) ? $payload['Prices'] : [];
            $payable = $this->minor($totals['TotalWithVat'] ?? null);
            $expected = new ImportedTotals($this->minor($totals['TotalWithoutVat'] ?? null) - $rounded['net'], $this->minor($totals['TotalVat'] ?? null) - $rounded['vat'], $payable - $rounded['gross'], $payable);
            $pdf = $this->pdf($context, $record);
        } catch (\InvalidArgumentException) {
            $reasons[] = self::INVALID_VALUE;
        } catch (IdokladFileUnreadable) {
            $reasons[] = self::PDF_UNREADABLE;
        }
        if (!$issueDate instanceof \DateTimeImmutable) {
            $reasons[] = self::INVALID_VALUE;
        }
        if (null !== $customerId && $language instanceof DocumentLanguage) {
            $lines = [...$lines, ...$this->deductions($context, $payload, $customerId, $language, $taxDocuments, $reasons)];
        }
        $reasons = array_values(array_unique($reasons));
        if ([] === $reasons && $older instanceof SeriesFormat) {
            $seriesId = $this->olderSeries($kind, $older);
            $notes[] = self::OLDER_NUMBERS;
        }
        if ([] !== $reasons || null === $seriesId || null === $customerId || !$customer instanceof DocumentParty || !$issuer instanceof DocumentParty || !$method instanceof PaymentMethod || !$language instanceof DocumentLanguage || !$expected instanceof ImportedTotals || !$issueDate instanceof \DateTimeImmutable) {
            return null;
        }

        if ('' !== $customer->name && !array_all([$customer->address->street, $customer->address->city, $customer->address->postalCode], static fn (string $part): bool => '' !== $part)) {
            $notes[] = self::CUSTOMER_ADDRESS_AS_ISSUED;
        }
        if (VatRegime::Payer === $regime && null === $issuer->vatId) {
            $notes[] = self::ISSUER_VAT_ID_AS_ISSUED;
        }
        $entity = $this->entityType($record);
        $iban = $this->text(\is_array($payload['MyAddress'] ?? null) ? $payload['MyAddress']['Iban'] ?? null : null);
        $metadata = \is_array($payload['Metadata'] ?? null) ? $payload['Metadata'] : [];
        $document = new InvoiceInput(
            $seriesId,
            $number,
            $customerId,
            $customer,
            $issueDate,
            $taxPoint,
            $this->date($payload['DateOfMaturity'] ?? null),
            $method,
            PaymentMethod::BankTransfer === $method && '' !== $iban ? $iban : null,
            $this->text($payload['VariableSymbol'] ?? null),
            $this->code($context, IdokladResource::ConstantSymbols, $payload['ConstantSymbolId'] ?? null) ?? '',
            $this->text($payload['OrderNumber'] ?? null),
            $this->text($payload['Description'] ?? null),
            $this->text($payload['ItemsTextPrefix'] ?? null),
            $this->text($payload['ItemsTextSuffix'] ?? null),
            $language,
            $lines,
            kind: $kind,
        );

        return new ImportedDocumentInput(
            $document,
            $issuer,
            $regime,
            array_any($items, static fn (array $item): bool => self::ITEM_ROUND === ($item['ItemType'] ?? null)) ? TotalRounding::WholeUnit : TotalRounding::None,
            $this->moment($metadata['DateCreated'] ?? null, $country) ?? $issueDate,
            \in_array($payload['IsSentToPurchaser'] ?? null, [1, 2], true) ? $this->logged($context, $record, $entity, self::SENT_EMAIL, $country) ?? $issueDate : null,
            // Exported = 1; Changed = 2 was changed after its export and is to be exported again.
            1 === ($payload['Exported'] ?? null) ? $this->logged($context, $record, $entity, self::EXPORT_TO_ACCOUNTING, $country) ?? $context->now() : null,
            $expected,
            self::SOURCE,
            $record->resource()->value.'/'.$record->externalId(),
            $context->runId,
            $pdf,
            $taxedAdvance,
            $taxedPayment,
        );
    }

    /**
     * The lines that deduct the advances an invoice accounts: Foresi's lines of
     * what the customer may deduct of each, as the issuing path offers them.
     *
     * @param array<mixed>                  $payload
     * @param array<int, list<string|null>> $taxDocuments the imported tax documents by the iDoklad id of their proforma
     * @param list<string>                  $reasons      filled with why an advance is not deducted
     *
     * @return list<LineInput>
     */
    private function deductions(ImportContext $context, array $payload, string $customerId, DocumentLanguage $language, array $taxDocuments, array &$reasons): array
    {
        $proformas = $this->proformasOf($payload);
        $offered = [] === $proformas ? [] : $this->deductible->for($customerId, null, $language);
        $lines = [];
        foreach ($proformas as $proforma) {
            $advanceId = $context->linkedTo(IdokladResource::ProformaInvoices, $proforma);
            if (null === $advanceId) {
                $reasons[] = self::ADVANCE_NOT_LINKED;

                continue;
            }
            $ids = [$advanceId, ...$taxDocuments[$proforma] ?? []];
            $found = array_filter($offered, static fn (Deductible $deductible): bool => \in_array($deductible->id, $ids, true));
            if ([] === $found) {
                $reasons[] = self::ADVANCE_NOT_DEDUCTIBLE;
            }
            foreach ($found as $deductible) {
                $lines = [...$lines, ...$deductible->lines];
            }
        }

        return $lines;
    }

    /**
     * A line as iDoklad priced it. A zero-rate line of a payer is reverse charge
     * when the customer on the document has a VAT ID: the VAT codes that say the
     * treatment are not in the snapshot, and an account with such invoices
     * charged them in reverse. Without the VAT ID its treatment (exempt, outside
     * the scope) is unknown, so it is null and the document refused.
     *
     * @param array<mixed> $item
     * @param array<mixed> $prices
     *
     * @throws \InvalidArgumentException when a value is missing or out of range
     */
    private function line(array $item, array $prices, VatRegime $regime, Currency $home, ?string $customerVatId): ?LineInput
    {
        $rateKind = \is_int($item['VatRateType'] ?? null) ? self::RATES[$item['VatRateType']] ?? null : null;
        $treatment = match (true) {
            VatRegime::Payer !== $regime => TaxTreatment::NotApplicable,
            $rateKind instanceof VatRateKind => TaxTreatment::Standard,
            self::RATE_ZERO === ($item['VatRateType'] ?? null) && null !== $customerVatId => TaxTreatment::ReverseCharge,
            default => null,
        };
        if (!$treatment instanceof TaxTreatment) {
            return null;
        }
        $priceType = \is_int($item['PriceType'] ?? null) ? self::PRICE_TYPES[$item['PriceType']] ?? null : null;
        if (!$priceType instanceof PriceType) {
            throw new \InvalidArgumentException('Unknown price type.');
        }

        return new LineInput(
            $this->text($item['Name'] ?? null),
            Quantity::fromString($this->decimal($item['Amount'] ?? null, 4)),
            $this->text($item['Unit'] ?? null),
            Money::of($this->decimal($prices['UnitPrice'] ?? null, 4), $home),
            $priceType,
            $treatment,
            $rateKind,
            null,
            Percent::fromString($this->decimal($item['DiscountPercentage'] ?? 0, 2)),
        );
    }

    /**
     * The series the document's numeric sequence became. The documented lists
     * of documents carry no sequence id, so without one it is the linked
     * sequence of the document's type whose numbers the number is, whatever
     * the year of the sequence: an account lists only this year's rows, and a
     * format with a year is the format of every year. When two formats read the
     * number ({YYYY}1{NNNN} and {YYYY}{NNNN} both read 202610001), the one with
     * more fixed characters is the one that wrote it. A number of no sequence
     * on its issue date may be of the sequence of its tax point's year, or of
     * the next or the last year: a sequence of a year runs on into the next.
     * When none reads it, null, and its shape is the format of a series of
     * older numbers in $older.
     */
    private function series(ImportContext $context, IdokladRecord $record, string $number, ?\DateTimeImmutable $issueDate, ?\DateTimeImmutable $taxPoint, ?SeriesFormat &$older): ?string
    {
        $payload = $record->payload();
        if (\is_int($payload['NumericSequenceId'] ?? null)) {
            return $context->linkedTo(IdokladResource::NumericSequences, $payload['NumericSequenceId']);
        }
        if (!$issueDate instanceof \DateTimeImmutable) {
            return null;
        }
        foreach ([$issueDate, $taxPoint ?? $issueDate, $issueDate->modify('+1 year'), $issueDate->modify('-1 year')] as $date) {
            $found = $this->readers($context, $record, $number, $date);
            if ([] !== $found) {
                $best = array_keys($found, max($found), true);

                return 1 === \count($best) ? $best[0] : null;
            }
        }
        $older = $this->shapeOf($number, $issueDate);

        return null;
    }

    /**
     * The linked sequences of the document's type that read the number on the date,
     * by the count of their fixed characters.
     *
     * @return array<string, int>
     */
    private function readers(ImportContext $context, IdokladRecord $record, string $number, \DateTimeImmutable $date): array
    {
        $found = [];
        foreach ($context->records(IdokladResource::NumericSequences) as $sequence) {
            $linked = $context->linkedTo(IdokladResource::NumericSequences, $sequence->externalId());
            if (null === $linked || $this->entityType($record) !== ($sequence->payload()['DocumentType'] ?? null)) {
                continue;
            }
            $format = $this->catalog->get($linked)->format();
            if (null !== $format->sequenceIn($number, $date)) {
                $found[$linked] = $this->fixedLength($format, $date);
            }
        }

        return $found;
    }

    /**
     * The format of a number's shape: its last run of digits is the sequence, of
     * its width, and four digits before it that are the issue year or one beside
     * it are the year; the rest is text. Null without digits, or with text no
     * series format holds.
     */
    private function shapeOf(string $number, \DateTimeImmutable $issueDate): ?SeriesFormat
    {
        if (1 !== preg_match('/^(.*?)(\d+)(\D*)$/D', $number, $parts)) {
            return null;
        }
        [, $head, $digits, $tail] = $parts;
        $year = (int) $issueDate->format('Y');
        // A year run straight into the sequence: 20230001 is the year and four digits.
        if ('' === $head && \strlen($digits) > 4 && abs((int) substr($digits, 0, 4) - $year) <= 1) {
            [$head, $digits] = ['{YYYY}', substr($digits, 4)];
        } elseif (1 === preg_match('/^(.*?)(\d{4})(\D.*)$/D', $head, $split) && abs((int) $split[2] - $year) <= 1) {
            $head = $split[1].'{YYYY}'.$split[3];
        }
        try {
            return SeriesFormat::fromString($head.'{'.str_repeat('N', \strlen($digits)).'}'.$tail);
        } catch (InvalidSeriesFormat) {
            return null;
        }
    }

    /**
     * The series of older numbers of the kind and format, created on the first of them.
     */
    private function olderSeries(DocumentKind $kind, SeriesFormat $format): string
    {
        foreach ($this->catalog->all($kind) as $series) {
            if ($series->format()->collidesWith($format)) {
                return $series->id();
            }
        }
        $series = new Series($this->names->free('iDoklad '.$format->toString()), $format, $kind);
        $this->catalog->store($series);

        return $series->id();
    }

    /** How many characters of the series' numbers are not the sequence. */
    private function fixedLength(SeriesFormat $format, \DateTimeImmutable $date): int
    {
        // Every series format holds exactly one run of N.
        $found = preg_match('/\{(N+)\}/', $format->toString(), $sequence);
        \assert(1 === $found);

        return \strlen($format->render($date, 0)) - \strlen($sequence[1]);
    }

    /**
     * The purchaser or the firm as the document printed them; null when the country is unknown.
     */
    private function party(ImportContext $context, mixed $address): ?DocumentParty
    {
        $address = \is_array($address) ? $address : [];
        $country = $context->record(IdokladResource::Countries, $this->id($address['CountryId'] ?? null))?->payload() ?? [];
        $languages = array_column($this->languages->all(), 'code');
        $code = Countries::find($this->text($country['Name'] ?? null), $languages) ?? Countries::find($this->text($country['NameEnglish'] ?? null), $languages);
        if (null === $code) {
            return null;
        }
        $name = $this->text($address['NickName'] ?? null);
        if ('' === $name) {
            $name = implode(' ', array_filter([$this->text($address['Title'] ?? null), $this->text($address['Firstname'] ?? null), $this->text($address['Surname'] ?? null)], static fn (string $part): bool => '' !== $part));
        }
        $email = $this->text($address['Email'] ?? null);
        $phone = $this->text($address['Phone'] ?? null);

        return new DocumentParty(
            $name,
            $this->optional($address['IdentificationNumber'] ?? null),
            $this->optional($address['VatIdentificationNumber'] ?? null),
            new Address($this->text($address['Street'] ?? null), $this->text($address['City'] ?? null), $this->text($address['PostalCode'] ?? null), $code),
            '',
            '' === $email ? null : $email,
            '' === $phone ? $this->text($address['Mobile'] ?? null) : $phone,
            $this->text($address['Www'] ?? null),
            null,
            null,
        );
    }

    /**
     * @param array<string, int|string|bool|null> $values
     */
    private function paymentMethod(ImportContext $context, mixed $optionId, array &$values): ?PaymentMethod
    {
        $name = $this->text($context->record(IdokladResource::PaymentOptions, $this->id($optionId))?->payload()['Name'] ?? null);
        foreach (self::PAYMENT_WORDS as $word => $method) {
            if (str_contains(mb_strtolower($name), $word)) {
                return $method;
            }
        }
        $values['payment_option'] = $name;

        return null;
    }

    /**
     * When the log last saw the action on the document; null without such an entry.
     */
    private function logged(ImportContext $context, IdokladRecord $record, int $entity, int $action, InvoicingCountry $country): ?\DateTimeImmutable
    {
        $log = $context->record(IdokladResource::Logs, $record->externalId())?->payload() ?? [];

        return $entity === ($log['EntityType'] ?? null) && $action === ($log['ActionType'] ?? null) ? $this->moment($log['DateOfAction'] ?? null, $country) : null;
    }

    /**
     * @throws IdokladFileUnreadable
     */
    private function pdf(ImportContext $context, IdokladRecord $record): ?string
    {
        $key = $record->pdfKey();
        $hash = $record->pdfSha256();
        if (!$context->writesFiles() || null === $key || null === $hash) {
            return null;
        }

        return $this->files->read($record->id(), $key, $hash);
    }

    /** The type of the document in iDoklad's numeric sequences and logs. */
    private function entityType(IdokladRecord $record): int
    {
        return match ($record->resource()) {
            IdokladResource::ProformaInvoices => 1,
            IdokladResource::IssuedTaxDocuments => 10,
            default => 0,
        };
    }

    private function code(ImportContext $context, IdokladResource $list, mixed $id): ?string
    {
        $code = $context->record($list, $this->id($id))?->payload()['Code'] ?? null;

        return \is_string($code) ? $code : null;
    }

    /**
     * @return array<string, int>
     */
    private function totals(string $prefix, ImportedTotals $totals): array
    {
        return [$prefix.'_net' => $totals->net, $prefix.'_vat' => $totals->vat, $prefix.'_gross' => $totals->gross, $prefix.'_payable' => $totals->payable];
    }

    /**
     * @throws \InvalidArgumentException when it is no number
     */
    private function minor(mixed $amount): int
    {
        return Money::of($this->decimal($amount, 4), Currency::of('CZK'))->minor();
    }

    /**
     * @throws \InvalidArgumentException when it is no number
     */
    private function decimal(mixed $value, int $decimals): string
    {
        if (!\is_int($value) && !\is_float($value)) {
            throw new \InvalidArgumentException('A number is missing.');
        }

        return \sprintf('%.'.$decimals.'F', $value);
    }

    /** A calendar date of iDoklad, "2026-10-01" or with a midnight time. */
    private function date(mixed $value): ?\DateTimeImmutable
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', substr($this->text($value), 0, 10));

        return false === $date ? null : $date;
    }

    /** A moment of iDoklad, written in the local time of the country without a zone. */
    private function moment(mixed $value, InvoicingCountry $country): ?\DateTimeImmutable
    {
        $text = $this->text($value);
        if (1 !== preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}/', $text)) {
            return null;
        }

        return new \DateTimeImmutable(substr($text, 0, 19), $country->timezone());
    }

    /** The iDoklad id a reference names; NO_ID when it names none. */
    private function id(mixed $value): int
    {
        return \is_int($value) ? $value : self::NO_ID;
    }

    private function optional(mixed $value): ?string
    {
        $text = $this->text($value);

        return '' === $text ? null : $text;
    }

    private function text(mixed $value): string
    {
        return \is_string($value) ? trim($value) : '';
    }
}
