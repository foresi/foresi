<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Invoicing\Contract;

/**
 * What a save asks for, on a new invoice and on an edit alike. Dates are calendar
 * dates: the day as written counts, in whatever time zone the object holds. Without
 * a series a new invoice takes the default one of its kind; a typed number is used as typed.
 * On an edit, no series and no typed number keep the ones the invoice has.
 *
 * Tax point and due date may be missing here, because IssueRules refuses that.
 *
 * Since module API 4.0.
 */
final readonly class InvoiceInput
{
    /** @var list<LineInput> */
    public array $lines;

    /**
     * @param array<LineInput>     $lines                       keys are discarded
     * @param bool                 $variableSymbolFollowsNumber the symbol was not typed: the save derives it from
     *                                                          the number it really gives, which a form only previews
     * @param DocumentKind         $kind                        what a new document is; its series must be of this
     *                                                          kind, and without one it takes the default of it
     * @param CorrectionInput|null $correction                  what a corrective tax document corrects; other kinds have none
     * @param string|null          $billedWork                  the work of another module a new invoice bills, as BilledWork
     *                                                          refers to it; its lines name their part of it by their source
     * @param bool                 $paidNote                    the document says it is paid already and asks for no payment,
     *                                                          whatever is recorded (since module API 4.6)
     */
    public function __construct(
        public ?string $seriesId,
        public ?string $typedNumber,
        public string $customerId,
        public ?DocumentParty $customerOnDocument,
        public \DateTimeImmutable $issueDate,
        public ?\DateTimeImmutable $taxPointDate,
        public ?\DateTimeImmutable $dueDate,
        public PaymentMethod $paymentMethod,
        public ?string $bankAccount,
        public string $variableSymbol,
        public string $constantSymbol,
        public string $orderNumber,
        public string $description,
        public string $textBefore,
        public string $textAfter,
        public DocumentLanguage $language,
        array $lines,
        public bool $variableSymbolFollowsNumber = false,
        public DocumentKind $kind = DocumentKind::Invoice,
        public ?TaxOnReceiptChoice $taxOnReceipt = null,
        public ?CorrectionInput $correction = null,
        public ?string $billedWork = null,
        public bool $paidNote = false,
    ) {
        $this->lines = array_values($lines);
    }

    /**
     * The day the rates are looked up on: the tax point of a tax document, the issue
     * date of an advance invoice; null for a tax document whose tax point is missing,
     * which IssueRules refuses.
     *
     * @param DocumentKind $kind what the document is: on an edit, what it was issued as
     */
    public function rateDate(DocumentKind $kind): ?\DateTimeImmutable
    {
        return $kind->isTaxDocument() ? $this->taxPointDate : $this->issueDate;
    }
}
