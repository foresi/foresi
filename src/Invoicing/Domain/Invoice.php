<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Invoicing\Domain;

use Doctrine\ORM\Mapping as ORM;
use Foresi\Audit\Domain\Audited;
use Foresi\Audit\Domain\AuditExcluded;
use Foresi\Invoicing\Contract\BilledWorkDraft;
use Foresi\Invoicing\Contract\CorrectionType;
use Foresi\Invoicing\Contract\DocumentKind;
use Foresi\Invoicing\Contract\DocumentLanguage;
use Foresi\Invoicing\Contract\DocumentParty;
use Foresi\Invoicing\Contract\NumberKey;
use Foresi\Invoicing\Contract\PaymentMethod;
use Foresi\Invoicing\Contract\Percent;
use Foresi\Invoicing\Contract\RateSummary;
use Foresi\Invoicing\Contract\TaxOnReceiptChoice;
use Foresi\Invoicing\Contract\TaxTreatment;
use Foresi\Invoicing\Contract\TotalRounding;
use Foresi\Invoicing\Contract\VatRegime;
use Foresi\Party\Contract\PartyRef;
use Foresi\Shared\Contract\Privacy\NotPersonalData;
use Foresi\Shared\Contract\Privacy\PersonalData;
use Foresi\Shared\Contract\Privacy\PersonalDataKind;
use Foresi\Shared\Domain\Currency;
use Foresi\Shared\Domain\Id;
use Foresi\Shared\Domain\Money;

/**
 * An issued invoice: there is no draft, saving issues it. The content stays
 * editable, every change audited, with the customer and the issuer as frozen
 * copies. The VAT regime and the rounding are fixed at issue. Series and
 * number stay open until the document is delivered, and a number it gives up stays
 * taken as an AbandonedNumber. In the trash an invoice keeps its number and content
 * and takes no change until it is restored; a delivered invoice cannot go there.
 *
 * Payments, corrections and sending hang on the id of the invoice in their own
 * tables; deliveredAt is what sending sets. A number is unique, trash
 * included. Create invoices through IssueInvoice.
 *
 * The export marks say what the accountant has: when the document was last
 * exported, and when it was first edited after that. They record a handover, not a
 * change of the document, so they hold in the trash too and leave the version
 * alone: a form opened before an export still saves.
 *
 * An invoice issued from a recurring template names the template and the date of
 * its occurrence, unique, so no occurrence is ever issued twice. The
 * trash keeps both, so trashing never lets the occurrence come again. Ordinary
 * invoices hold null in both, which repeats freely.
 *
 * An invoice brought over from another system names that source, its id there and
 * the run that brought it, unique, so no document arrives twice. It may
 * keep the PDF the source drew as its original. Create these through
 * ImportIssuedDocument.
 */
#[ORM\Entity]
#[ORM\Table(name: 'invoice')]
#[ORM\Index(name: 'idx_invoice_issue_date', columns: ['issue_date'])]
#[ORM\Index(name: 'idx_invoice_tax_point', columns: ['tax_point_date'])]
#[ORM\Index(name: 'idx_invoice_series', columns: ['series_id'])]
#[ORM\Index(name: 'idx_invoice_customer', columns: ['customer_id'])]
#[ORM\UniqueConstraint(name: 'uniq_invoice_number', columns: ['number_key'])]
#[ORM\UniqueConstraint(name: 'uniq_invoice_occurrence', columns: ['recurring_invoice_id', 'recurring_occurrence'])]
#[ORM\UniqueConstraint(name: 'uniq_invoice_taxed_payment', columns: ['advance_invoice_id', 'payment_id'])]
#[ORM\Index(name: 'idx_invoice_payment', columns: ['payment_id'])]
#[ORM\Index(name: 'idx_invoice_deducted_by', columns: ['deducted_by_invoice_id'])]
#[ORM\Index(name: 'idx_invoice_corrected', columns: ['corrected_invoice_id'])]
#[ORM\UniqueConstraint(name: 'uniq_invoice_import', columns: ['import_source', 'import_external_id'])]
#[ORM\Index(name: 'idx_invoice_import_run', columns: ['import_run_id'])]
class Invoice implements Audited
{
    /** The longest format of a series with the longest sequence it can hold. */
    public const int MAX_NUMBER_LENGTH = 80;
    public const int MAX_LINES = BilledWorkDraft::MAX_LINES;
    /** Twelve digits before the decimal point, which is what a printed document has room for. */
    public const int MAX_AMOUNT_MINOR = 99_999_999_999_999;
    public const int MAX_ORDER_NUMBER_LENGTH = 64;
    public const int MAX_CONSTANT_SYMBOL_LENGTH = 10;
    public const int MAX_REASON_LENGTH = 500;
    public const int MAX_CORRECTION_REASON_LENGTH = 500;
    public const int MAX_IMPORT_SOURCE_LENGTH = 32;
    public const int MAX_IMPORT_EXTERNAL_ID_LENGTH = 64;

    #[ORM\Id]
    #[ORM\Column(type: 'guid')]
    private string $id;

    // Goes up with every save, so a form can tell it was opened before the last one. A technical
    // value, so left out of the audit log: a save that changes nothing leaves no entry.
    #[AuditExcluded]
    #[ORM\Column(type: 'integer')]
    private int $version = 1;

    #[ORM\Column(type: 'string', length: 32, enumType: DocumentKind::class)]
    private DocumentKind $kind;

    #[ORM\Column(name: 'number_key', type: 'string', length: self::MAX_NUMBER_LENGTH)]
    private string $numberKey;

    #[ORM\ManyToOne(targetEntity: PartyRef::class)]
    #[ORM\JoinColumn(name: 'customer_id', nullable: false, onDelete: 'RESTRICT')]
    private PartyRef $customerParty;

    #[ORM\Embedded(class: DocumentParty::class, columnPrefix: 'customer_')]
    private DocumentParty $customer;

    /** One unit of the currency in the firm's currency; 1 for a document in the firm's currency. */
    #[ORM\Column(name: 'exchange_rate', type: 'string', length: 32)]
    private string $exchangeRate = '1';

    /** The day the rate was published on; null for the firm's currency and for a typed rate. */
    #[ORM\Column(name: 'exchange_rate_date', type: 'date_immutable', nullable: true)]
    private ?\DateTimeImmutable $exchangeRateDate = null;

    /**
     * The rate summaries in the firm's currency, fixed when the rate or the lines are
     * saved, so a document's VAT in the firm's currency never changes on read. Null for
     * a document in the firm's currency, whose own summaries are those.
     *
     * @var array{currency: string, summaries: list<array{treatment: string, rate: ?string, base: int, vat: int, gross: int}>}|null
     */
    #[NotPersonalData]
    #[ORM\Column(name: 'home_summaries', type: 'json', nullable: true)]
    private ?array $homeSummaries = null;

    #[ORM\Column(name: 'issue_date', type: 'date_immutable')]
    private \DateTimeImmutable $issueDate;

    // NULL on an advance invoice, which is no tax document.
    #[ORM\Column(name: 'tax_point_date', type: 'date_immutable', nullable: true)]
    private ?\DateTimeImmutable $taxPointDate;

    #[ORM\Column(name: 'due_date', type: 'date_immutable')]
    private \DateTimeImmutable $dueDate;

    #[ORM\Column(name: 'payment_method', type: 'string', length: 32, enumType: PaymentMethod::class)]
    private PaymentMethod $paymentMethod;

    #[ORM\Column(name: 'bank_account', type: 'string', length: 34, nullable: true)]
    #[PersonalData]
    private ?string $bankAccount;

    #[ORM\Column(name: 'variable_symbol', type: 'string', length: 10)]
    private string $variableSymbol;

    #[ORM\Column(name: 'constant_symbol', type: 'string', length: self::MAX_CONSTANT_SYMBOL_LENGTH)]
    private string $constantSymbol;

    #[ORM\Column(name: 'order_number', type: 'string', length: self::MAX_ORDER_NUMBER_LENGTH)]
    private string $orderNumber;

    #[ORM\Column(type: 'text')]
    #[PersonalData(PersonalDataKind::FreeText)]
    private string $description;

    #[ORM\Column(name: 'text_before', type: 'text')]
    #[PersonalData(PersonalDataKind::FreeText)]
    private string $textBefore;

    #[ORM\Column(name: 'text_after', type: 'text')]
    #[PersonalData(PersonalDataKind::FreeText)]
    private string $textAfter;

    #[ORM\Column(type: 'string', length: 2, enumType: DocumentLanguage::class, options: ['fixed' => true])]
    private DocumentLanguage $language;

    #[ORM\Column(name: 'net_minor', type: 'bigint')]
    private int $netMinor = 0;

    #[ORM\Column(name: 'vat_minor', type: 'bigint')]
    private int $vatMinor = 0;

    #[ORM\Column(name: 'rounding_minor', type: 'bigint')]
    private int $roundingMinor = 0;

    #[ORM\Column(name: 'payable_minor', type: 'bigint')]
    private int $payableMinor = 0;

    #[ORM\Column(name: 'delivered_at', type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $deliveredAt = null;

    #[ORM\Column(name: 'deleted_at', type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $deletedAt = null;

    #[ORM\Column(name: 'exported_at', type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $exportedAt = null;

    // Set only while exportedAt is: the first edit of the content after the export.
    #[ORM\Column(name: 'changed_after_export_at', type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $changedAfterExportAt = null;

    #[ORM\Column(name: 'deleted_by', type: 'guid', nullable: true)]
    private ?string $deletedBy = null;

    #[ORM\Column(name: 'deleted_reason', type: 'text', nullable: true)]
    #[PersonalData(PersonalDataKind::FreeText)]
    private ?string $deletedReason = null;

    // Only an advance invoice holds a choice; NULL follows the rules.
    #[ORM\Column(name: 'tax_on_receipt', type: 'string', length: 8, nullable: true, enumType: TaxOnReceiptChoice::class)]
    private ?TaxOnReceiptChoice $taxOnReceipt;

    #[ORM\Column(name: 'advance_invoice_id', type: 'guid', nullable: true)]
    private ?string $advanceInvoiceId = null;

    #[ORM\Column(name: 'payment_id', type: 'guid', nullable: true)]
    private ?string $paymentId = null;

    // Claimed by the invoice that deducts this tax document or advance, by a statement that refuses a second claim.
    #[AuditExcluded]
    #[ORM\Column(name: 'deducted_by_invoice_id', type: 'guid', nullable: true)]
    private ?string $deductedByInvoiceId = null;

    #[ORM\Column(name: 'deducts_advances', type: 'boolean', options: ['default' => false])]
    private bool $deductsAdvances = false;

    /** It says it is paid already and asks for no payment, whatever is recorded, as Fakturoid's "Neplaťte, již uhrazeno". */
    #[ORM\Column(name: 'paid_note', type: 'boolean', options: ['default' => false])]
    private bool $paidNote;

    // Only a corrective tax document names the document it corrects, why, how and the day of the fact.
    #[ORM\Column(name: 'corrected_invoice_id', type: 'guid', nullable: true)]
    private ?string $correctedInvoiceId = null;

    #[ORM\Column(name: 'correction_reason', type: 'text', nullable: true)]
    #[PersonalData(PersonalDataKind::FreeText)]
    private ?string $correctionReason = null;

    #[ORM\Column(name: 'correction_type', type: 'string', length: 8, nullable: true, enumType: CorrectionType::class)]
    private ?CorrectionType $correctionType = null;

    #[ORM\Column(name: 'decisive_date', type: 'date_immutable', nullable: true)]
    private ?\DateTimeImmutable $decisiveDate = null;

    #[ORM\Column(name: 'recurring_invoice_id', type: 'guid', nullable: true)]
    private ?string $recurringInvoiceId = null;

    #[ORM\Column(name: 'recurring_occurrence', type: 'date_immutable', nullable: true)]
    private ?\DateTimeImmutable $recurringOccurrence = null;

    #[ORM\Column(name: 'import_source', type: 'string', length: self::MAX_IMPORT_SOURCE_LENGTH, nullable: true)]
    private ?string $importSource = null;

    #[ORM\Column(name: 'import_external_id', type: 'string', length: self::MAX_IMPORT_EXTERNAL_ID_LENGTH, nullable: true)]
    private ?string $importExternalId = null;

    #[ORM\Column(name: 'import_run_id', type: 'guid', nullable: true)]
    private ?string $importRunId = null;

    #[ORM\Column(name: 'imported_at', type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $importedAt = null;

    #[ORM\Column(name: 'original_pdf_key', type: 'string', length: 255, nullable: true)]
    #[PersonalData(PersonalDataKind::File)]
    private ?string $originalPdfKey = null;

    #[ORM\Column(name: 'original_pdf_sha256', type: 'string', length: 64, nullable: true, options: ['fixed' => true])]
    private ?string $originalPdfSha256 = null;

    public function __construct(
        #[ORM\ManyToOne(targetEntity: Series::class)]
        #[ORM\JoinColumn(name: 'series_id', nullable: false, onDelete: 'RESTRICT')]
        private Series $series,
        #[ORM\Column(name: 'number', type: 'string', length: self::MAX_NUMBER_LENGTH)]
        private string $number,
        #[ORM\Column(name: 'vat_regime', type: 'string', length: 16, enumType: VatRegime::class)]
        private readonly VatRegime $vatRegime,
        #[ORM\Column(type: 'string', length: 16, enumType: TotalRounding::class)]
        private readonly TotalRounding $rounding,
        #[ORM\Column(type: 'currency', length: 3, options: ['fixed' => true])]
        private readonly Currency $currency,
        #[ORM\Embedded(class: DocumentParty::class, columnPrefix: 'issuer_')]
        private readonly DocumentParty $issuer,
        InvoiceChange $content,
        #[ORM\Column(name: 'created_by', type: 'guid', nullable: true)]
        private readonly ?string $createdBy,
        #[ORM\Column(name: 'created_at', type: 'datetime_immutable')]
        private readonly \DateTimeImmutable $createdAt,
    ) {
        $this->id = Id::generate();
        $this->kind = $series->kind();
        $this->numberKey = NumberKey::of($this->number);
        $this->refuseWrongTaxPoint($content);
        $this->issueDate = $content->issueDate;
        $this->taxPointDate = $content->taxPointDate;
        $this->dueDate = $content->dueDate;
        $this->applyContent($content);
    }

    /**
     * Every save of the content, whether or not it changed a value: an exported
     * document is then changed after its export, from the first such save on.
     *
     * @throws \DomainException for an invoice in the trash
     */
    public function change(InvoiceChange $change, \DateTimeImmutable $at): void
    {
        $this->refuseTrashed();
        $this->refuseWrongTaxPoint($change);
        // A new object for the same day would count as a change and reach the audit log.
        $this->issueDate = $this->keepDay($this->issueDate, $change->issueDate);
        $this->taxPointDate = $change->taxPointDate instanceof \DateTimeImmutable ? $this->keepDay($this->taxPointDate ?? $change->taxPointDate, $change->taxPointDate) : null;
        $this->dueDate = $this->keepDay($this->dueDate, $change->dueDate);
        $this->applyContent($change);
        if ($this->exportedAt instanceof \DateTimeImmutable) {
            $this->changedAfterExportAt ??= $at;
        }
        ++$this->version;
    }

    /**
     * @throws \DomainException for an invoice in the trash
     */
    public function assignTotals(DocumentTotals $totals): void
    {
        $this->refuseTrashed();
        $this->netMinor = $totals->net->minor();
        $this->vatMinor = $totals->vat->minor();
        $this->roundingMinor = $totals->rounding->minor();
        $this->payableMinor = $totals->payable->minor();
    }

    /**
     * Whether saving these values would give the invoice another series or number.
     */
    public function isRenumberedBy(?string $seriesId, ?string $typedNumber): bool
    {
        return (null !== $seriesId && $seriesId !== $this->series->id())
            || (null !== $typedNumber && trim($typedNumber) !== $this->number);
    }

    /**
     * @return AbandonedNumber|null the number given up, to be stored; null when only
     *                              its punctuation or case changed, as the number is the same
     *
     * @throws \DomainException once delivered, for an invoice in the trash, or for a series of another kind
     */
    public function changeNumber(Series $series, string $number): ?AbandonedNumber
    {
        $this->refuseTrashed();
        if ($this->isDelivered()) {
            throw new \DomainException('Series and number are fixed once the document is delivered.');
        }
        if ($series->kind() !== $this->kind) {
            throw new \DomainException('A document keeps its kind, so it takes a series of that kind.');
        }
        $key = NumberKey::of($number);
        $abandoned = $key === $this->numberKey ? null : new AbandonedNumber($this, $this->number);
        $this->series = $series;
        $this->number = $number;
        $this->numberKey = $key;
        ++$this->version;

        return $abandoned;
    }

    /**
     * Repeatable: the first date stays.
     *
     * @throws \DomainException for an invoice in the trash
     */
    public function markDelivered(\DateTimeImmutable $at): void
    {
        $this->refuseTrashed();
        if (!$this->isDelivered()) {
            $this->deliveredAt = $at;
            ++$this->version;
        }
    }

    /**
     * @throws InvalidDeletionReason without a usable reason
     * @throws \DomainException      once delivered, or when it is in the trash already
     */
    public function trash(\DateTimeImmutable $at, ?string $userId, string $reason): void
    {
        $this->refuseTrashed();
        if ($this->isDelivered()) {
            throw new \DomainException('A delivered document cannot be deleted.');
        }
        $reason = trim($reason);
        if ('' === $reason) {
            throw InvalidDeletionReason::missing();
        }
        if (mb_strlen($reason) > self::MAX_REASON_LENGTH) {
            throw InvalidDeletionReason::tooLong();
        }
        $this->deletedAt = $at;
        $this->deletedBy = $userId;
        $this->deletedReason = $reason;
        ++$this->version;
    }

    /**
     * Exporting again takes the new moment and forgets an edit before it.
     */
    public function markExported(\DateTimeImmutable $at): void
    {
        $this->exportedAt = $at;
        $this->changedAfterExportAt = null;
    }

    public function clearExport(): void
    {
        $this->exportedAt = null;
        $this->changedAfterExportAt = null;
    }

    /**
     * The audit log keeps who deleted it, when and why.
     */
    public function restore(): void
    {
        if (!$this->isTrashed()) {
            return;
        }
        $this->deletedAt = null;
        $this->deletedBy = null;
        $this->deletedReason = null;
        ++$this->version;
    }

    /**
     * Names the template and the occurrence this invoice was issued for. Set once, at
     * issue, by the occurrence that locked the template.
     *
     * @throws \DomainException when the invoice already came from an occurrence
     */
    public function issuedFrom(string $recurringId, \DateTimeImmutable $occurrence): void
    {
        if (null !== $this->recurringInvoiceId) {
            throw new \DomainException('An invoice is issued from one occurrence only.');
        }
        $this->recurringInvoiceId = $recurringId;
        $this->recurringOccurrence = new \DateTimeImmutable($occurrence->format('Y-m-d'));
    }

    /**
     * Names where an imported document came from, set once right after it was created.
     * The source had delivered and exported it already, so both marks come as they
     * were there: they leave the version alone, which stays that of the import until
     * something changes the document here, and the export counts as unchanged since.
     *
     * @throws \DomainException when the invoice was imported already
     */
    public function importedFrom(string $source, string $externalId, string $runId, \DateTimeImmutable $at, ?\DateTimeImmutable $deliveredAt, ?\DateTimeImmutable $exportedAt): void
    {
        if (null !== $this->importSource) {
            throw new \DomainException('A document is imported once.');
        }
        $this->importSource = $source;
        $this->importExternalId = $externalId;
        $this->importRunId = $runId;
        $this->importedAt = $at;
        $this->deliveredAt = $deliveredAt;
        $this->exportedAt = $exportedAt;
    }

    /**
     * The PDF the source drew, kept beside the database under this key.
     */
    public function keepOriginal(string $key, string $sha256): void
    {
        $this->originalPdfKey = $key;
        $this->originalPdfSha256 = $sha256;
    }

    /**
     * Erases the customer once the law no longer keeps the invoice (ADR 0058):
     * the copy of the customer becomes the erased one given, and the original
     * PDF, which shows the customer too, is no longer named, as its file goes.
     * In the trash too: an erasure is no edit of the content.
     */
    public function eraseCustomer(DocumentParty $erased): void
    {
        $this->customer = $erased;
        $this->originalPdfKey = null;
        $this->originalPdfSha256 = null;
    }

    public function importSource(): ?string
    {
        return $this->importSource;
    }

    public function importExternalId(): ?string
    {
        return $this->importExternalId;
    }

    public function importRunId(): ?string
    {
        return $this->importRunId;
    }

    public function importedAt(): ?\DateTimeImmutable
    {
        return $this->importedAt;
    }

    public function originalPdfKey(): ?string
    {
        return $this->originalPdfKey;
    }

    public function originalPdfSha256(): ?string
    {
        return $this->originalPdfSha256;
    }

    /**
     * Names the advance invoice and the payment a tax document on payment taxes. Set
     * once, at issue; the pair is unique, so no payment is taxed twice.
     *
     * @throws \DomainException for another kind of document, or one that taxes a payment already
     */
    public function taxesPayment(string $advanceId, string $paymentId): void
    {
        if (DocumentKind::PaymentTaxDocument !== $this->kind || null !== $this->paymentId) {
            throw new \DomainException('Only a tax document on payment taxes a payment, and only one.');
        }
        $this->advanceInvoiceId = $advanceId;
        $this->paymentId = $paymentId;
    }

    /**
     * A tax document on payment that went to the trash when part of its payment was
     * refunded before the customer got it gives its payment up to the one issued for
     * what stays paid. It keeps its advance, and never taxes a payment again.
     *
     * @throws \DomainException for another kind of document, or one not in the trash
     */
    public function givesUpPayment(): void
    {
        if (DocumentKind::PaymentTaxDocument !== $this->kind || !$this->isTrashed()) {
            throw new \DomainException('Only a tax document on payment in the trash gives up its payment.');
        }
        $this->paymentId = null;
    }

    /**
     * Whether a tax document on payment gave its payment up to another one.
     */
    public function isReplaced(): bool
    {
        return DocumentKind::PaymentTaxDocument === $this->kind && null !== $this->advanceInvoiceId && null === $this->paymentId;
    }

    /**
     * The advance invoice whose payment a tax document on payment taxes.
     */
    public function advanceInvoiceId(): ?string
    {
        return $this->advanceInvoiceId;
    }

    /**
     * The payment a tax document on payment taxes.
     */
    public function paymentId(): ?string
    {
        return $this->paymentId;
    }

    /**
     * Whether lines of this invoice deduct advances: a payable of zero or less is
     * then settled by them.
     */
    public function markDeductions(bool $deducts): void
    {
        $this->deductsAdvances = $deducts;
    }

    public function deductsAdvances(): bool
    {
        return $this->deductsAdvances;
    }

    public function paidNote(): bool
    {
        return $this->paidNote;
    }

    /**
     * The invoice that deducts this tax document or advance invoice.
     */
    public function deductedByInvoiceId(): ?string
    {
        return $this->deductedByInvoiceId;
    }

    /**
     * Names what a corrective tax document corrects, why, how and the day of the
     * fact. An edit may reword it, never move it to another document.
     *
     * @throws \DomainException for another kind, or for another corrected document
     */
    public function corrects(string $invoiceId, string $reason, CorrectionType $type, \DateTimeImmutable $decisiveDate): void
    {
        if (DocumentKind::CorrectionDocument !== $this->kind) {
            throw new \DomainException('Only a corrective tax document corrects a document.');
        }
        if (null !== $this->correctedInvoiceId && $invoiceId !== $this->correctedInvoiceId) {
            throw new \DomainException('A corrective tax document keeps the document it corrects.');
        }
        $this->correctedInvoiceId = $invoiceId;
        $this->correctionReason = $reason;
        $this->correctionType = $type;
        $this->decisiveDate = $this->decisiveDate instanceof \DateTimeImmutable && $this->decisiveDate->format('Y-m-d') === $decisiveDate->format('Y-m-d') ? $this->decisiveDate : $decisiveDate;
    }

    /**
     * The document a corrective tax document corrects.
     */
    public function correctedInvoiceId(): ?string
    {
        return $this->correctedInvoiceId;
    }

    public function correctionReason(): ?string
    {
        return $this->correctionReason;
    }

    public function correctionType(): ?CorrectionType
    {
        return $this->correctionType;
    }

    /**
     * The day of the fact that a corrective tax document corrects.
     */
    public function decisiveDate(): ?\DateTimeImmutable
    {
        return $this->decisiveDate;
    }

    public function recurringInvoiceId(): ?string
    {
        return $this->recurringInvoiceId;
    }

    public function recurringOccurrence(): ?\DateTimeImmutable
    {
        return $this->recurringOccurrence;
    }

    public function isTrashed(): bool
    {
        return $this->deletedAt instanceof \DateTimeImmutable;
    }

    public function isDelivered(): bool
    {
        return $this->deliveredAt instanceof \DateTimeImmutable;
    }

    public function id(): string
    {
        return $this->id;
    }

    public function version(): int
    {
        return $this->version;
    }

    public function series(): Series
    {
        return $this->series;
    }

    public function kind(): DocumentKind
    {
        return $this->kind;
    }

    public function number(): string
    {
        return $this->number;
    }

    public function numberKey(): string
    {
        return $this->numberKey;
    }

    public function vatRegime(): VatRegime
    {
        return $this->vatRegime;
    }

    public function rounding(): TotalRounding
    {
        return $this->rounding;
    }

    public function currency(): Currency
    {
        return $this->currency;
    }

    public function exchangeRate(): string
    {
        return $this->exchangeRate;
    }

    public function exchangeRateDate(): ?\DateTimeImmutable
    {
        return $this->exchangeRateDate;
    }

    /**
     * Fixes the rate of a document in another currency and its summaries in the
     * firm's currency; a document in the firm's currency keeps the rate 1 and has none.
     *
     * @param list<RateSummary> $homeSummaries
     *
     * @throws \DomainException for an invoice in the trash
     */
    public function fixRate(string $rate, ?\DateTimeImmutable $publishedOn, Currency $home, array $homeSummaries): void
    {
        $this->refuseTrashed();
        if ($home === $this->currency) {
            $this->exchangeRate = '1';
            $this->exchangeRateDate = null;
            $this->homeSummaries = null;

            return;
        }
        $this->exchangeRate = $rate;
        // A new object for the same day would count as a change and reach the audit log.
        $this->exchangeRateDate = $publishedOn instanceof \DateTimeImmutable && $this->exchangeRateDate instanceof \DateTimeImmutable
            ? $this->keepDay($this->exchangeRateDate, $publishedOn)
            : $publishedOn;
        $this->homeSummaries = [
            'currency' => $home->code(),
            'summaries' => array_map(static fn (RateSummary $summary): array => [
                'treatment' => $summary->treatment->value,
                'rate' => $summary->rate?->decimal(),
                'base' => $summary->base->minor(),
                'vat' => $summary->vat->minor(),
                'gross' => $summary->gross->minor(),
            ], $homeSummaries),
        ];
    }

    /**
     * The currency of the firm the document was issued by.
     */
    public function homeCurrency(): Currency
    {
        return null === $this->homeSummaries ? $this->currency : Currency::of($this->homeSummaries['currency']);
    }

    /**
     * @return list<RateSummary>|null null for a document in the firm's currency
     */
    public function homeSummaries(): ?array
    {
        if (null === $this->homeSummaries) {
            return null;
        }
        $home = $this->homeCurrency();

        return array_map(static fn (array $row): RateSummary => new RateSummary(
            TaxTreatment::from($row['treatment']),
            null === $row['rate'] ? null : Percent::fromString($row['rate']),
            Money::ofMinor($row['base'], $home),
            Money::ofMinor($row['vat'], $home),
            Money::ofMinor($row['gross'], $home),
        ), $this->homeSummaries['summaries']);
    }

    public function customerParty(): PartyRef
    {
        return $this->customerParty;
    }

    public function customer(): DocumentParty
    {
        return $this->customer;
    }

    public function issuer(): DocumentParty
    {
        return $this->issuer;
    }

    public function issueDate(): \DateTimeImmutable
    {
        return $this->issueDate;
    }

    /**
     * Null on an advance invoice, which is no tax document.
     */
    public function taxPointDate(): ?\DateTimeImmutable
    {
        return $this->taxPointDate;
    }

    /**
     * The day the VAT rates of the lines were taken on.
     */
    public function rateDate(): \DateTimeImmutable
    {
        return $this->taxPointDate ?? $this->issueDate;
    }

    public function dueDate(): \DateTimeImmutable
    {
        return $this->dueDate;
    }

    public function paymentMethod(): PaymentMethod
    {
        return $this->paymentMethod;
    }

    public function bankAccount(): ?string
    {
        return $this->bankAccount;
    }

    public function variableSymbol(): string
    {
        return $this->variableSymbol;
    }

    public function constantSymbol(): string
    {
        return $this->constantSymbol;
    }

    public function orderNumber(): string
    {
        return $this->orderNumber;
    }

    public function description(): string
    {
        return $this->description;
    }

    public function textBefore(): string
    {
        return $this->textBefore;
    }

    public function textAfter(): string
    {
        return $this->textAfter;
    }

    public function language(): DocumentLanguage
    {
        return $this->language;
    }

    /**
     * What a person chose about tax documents on the payments of an advance invoice;
     * null follows the rules, and is all any other document holds.
     */
    public function taxOnReceipt(): ?TaxOnReceiptChoice
    {
        return $this->taxOnReceipt;
    }

    public function net(): Money
    {
        return Money::ofMinor($this->netMinor, $this->currency);
    }

    public function vat(): Money
    {
        return Money::ofMinor($this->vatMinor, $this->currency);
    }

    /**
     * The exact total, without the rounding of the payable amount.
     */
    public function gross(): Money
    {
        return $this->net()->plus($this->vat());
    }

    public function totalRounding(): Money
    {
        return Money::ofMinor($this->roundingMinor, $this->currency);
    }

    public function payable(): Money
    {
        return Money::ofMinor($this->payableMinor, $this->currency);
    }

    public function deliveredAt(): ?\DateTimeImmutable
    {
        return $this->deliveredAt;
    }

    public function exportedAt(): ?\DateTimeImmutable
    {
        return $this->exportedAt;
    }

    public function changedAfterExportAt(): ?\DateTimeImmutable
    {
        return $this->changedAfterExportAt;
    }

    public function exportState(): ExportState
    {
        return ExportState::of($this->exportedAt, $this->changedAfterExportAt);
    }

    public function deletedAt(): ?\DateTimeImmutable
    {
        return $this->deletedAt;
    }

    public function deletedBy(): ?string
    {
        return $this->deletedBy;
    }

    public function deletedReason(): ?string
    {
        return $this->deletedReason;
    }

    public function createdBy(): ?string
    {
        return $this->createdBy;
    }

    public function createdAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    private function applyContent(InvoiceChange $content): void
    {
        $this->customerParty = $content->customerParty;
        $this->customer = $content->customer;
        $this->paymentMethod = $content->paymentMethod;
        $this->bankAccount = $content->bankAccount;
        $this->variableSymbol = $content->variableSymbol;
        $this->constantSymbol = $content->constantSymbol;
        $this->orderNumber = $content->orderNumber;
        $this->description = $content->description;
        $this->textBefore = $content->textBefore;
        $this->textAfter = $content->textAfter;
        $this->language = $content->language;
        $this->taxOnReceipt = DocumentKind::Advance === $this->kind ? $content->taxOnReceipt : null;
        // Only a document that asks for a payment can say there is none to make.
        $this->paidNote = $this->kind->isPayable() && $content->paidNote;
    }

    private function keepDay(\DateTimeImmutable $stored, \DateTimeImmutable $given): \DateTimeImmutable
    {
        return $stored->format('Y-m-d') === $given->format('Y-m-d') ? $stored : $given;
    }

    private function refuseTrashed(): void
    {
        if ($this->isTrashed()) {
            throw new \DomainException('A document in the trash takes no change until it is restored.');
        }
    }

    /**
     * @throws \DomainException for a tax document without a tax point, or an advance with one
     */
    private function refuseWrongTaxPoint(InvoiceChange $content): void
    {
        if ($this->kind->isTaxDocument() !== $content->taxPointDate instanceof \DateTimeImmutable) {
            throw new \DomainException('A tax document has a tax point, and an advance invoice has none.');
        }
    }
}
