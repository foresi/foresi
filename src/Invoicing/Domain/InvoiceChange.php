<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Invoicing\Domain;

use Foresi\Invoicing\Contract\DocumentKind;
use Foresi\Invoicing\Contract\DocumentLanguage;
use Foresi\Invoicing\Contract\DocumentParty;
use Foresi\Invoicing\Contract\InvoiceInput;
use Foresi\Invoicing\Contract\PaymentMethod;
use Foresi\Invoicing\Contract\TaxOnReceiptChoice;
use Foresi\Party\Contract\PartyRef;
use Foresi\Party\Domain\Iban;

/**
 * What can change on an invoice after it is issued. A tax point only on a tax
 * document: an advance invoice has none.
 */
final readonly class InvoiceChange
{
    public function __construct(
        public PartyRef $customerParty,
        public DocumentParty $customer,
        public \DateTimeImmutable $issueDate,
        public ?\DateTimeImmutable $taxPointDate,
        public \DateTimeImmutable $dueDate,
        public PaymentMethod $paymentMethod,
        public ?string $bankAccount,
        public string $variableSymbol,
        public string $constantSymbol,
        public string $orderNumber,
        public string $description,
        public string $textBefore,
        public string $textAfter,
        public DocumentLanguage $language,
        public ?TaxOnReceiptChoice $taxOnReceipt = null,
        public bool $paidNote = false,
    ) {
    }

    /**
     * The editable fields of a document, once IssueRules accepted the input. A
     * document that is no tax document drops the tax point.
     *
     * @param DocumentKind $kind what the document is: on an edit, what it was issued as
     */
    public static function of(InvoiceInput $input, PartyRef $customerParty, DocumentParty $customer, DocumentKind $kind): self
    {
        return new self(
            $customerParty,
            $customer,
            $input->issueDate,
            $kind->isTaxDocument() ? $input->taxPointDate ?? throw new \LogicException('IssueRules refuses a missing tax point.') : null,
            $input->dueDate ?? throw new \LogicException('IssueRules refuses a missing due date.'),
            $input->paymentMethod,
            PaymentMethod::BankTransfer === $input->paymentMethod && null !== $input->bankAccount ? Iban::fromString($input->bankAccount)->toString() : null,
            $input->variableSymbol,
            $input->constantSymbol,
            $input->orderNumber,
            $input->description,
            $input->textBefore,
            $input->textAfter,
            $input->language,
            $input->taxOnReceipt,
            $input->paidNote,
        );
    }

    /**
     * The day the VAT rates of the lines are taken on: the tax point, or the issue
     * date of a document that has none, such as an advance invoice.
     */
    public function rateDate(): \DateTimeImmutable
    {
        return $this->taxPointDate ?? $this->issueDate;
    }

    /**
     * @param callable(string): string $text applied to the order number, the description and the texts before and after the lines
     */
    public function withTexts(callable $text): self
    {
        return new self(
            $this->customerParty,
            $this->customer,
            $this->issueDate,
            $this->taxPointDate,
            $this->dueDate,
            $this->paymentMethod,
            $this->bankAccount,
            $this->variableSymbol,
            $this->constantSymbol,
            $text($this->orderNumber),
            $text($this->description),
            $text($this->textBefore),
            $text($this->textAfter),
            $this->language,
            $this->taxOnReceipt,
            $this->paidNote,
        );
    }

    public function withVariableSymbol(string $variableSymbol): self
    {
        return new self(
            $this->customerParty,
            $this->customer,
            $this->issueDate,
            $this->taxPointDate,
            $this->dueDate,
            $this->paymentMethod,
            $this->bankAccount,
            $variableSymbol,
            $this->constantSymbol,
            $this->orderNumber,
            $this->description,
            $this->textBefore,
            $this->textAfter,
            $this->language,
            $this->taxOnReceipt,
            $this->paidNote,
        );
    }
}
