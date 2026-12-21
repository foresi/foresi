<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Country\Integration\Invoicing\CzechRepublic;

use Foresi\Country\CzechRepublic\Party\CzechBankAccount;
use Foresi\Country\CzechRepublic\Party\CzechBanks;
use Foresi\Invoicing\Contract\CorrectedDocument;
use Foresi\Invoicing\Contract\DocumentKind;
use Foresi\Invoicing\Contract\DocumentLine;
use Foresi\Invoicing\Contract\DocumentParty;
use Foresi\Invoicing\Contract\IssuedDocument;
use Foresi\Invoicing\Contract\LineAmounts;
use Foresi\Invoicing\Contract\PaymentMethod;
use Foresi\Invoicing\Contract\Percent;
use Foresi\Invoicing\Contract\PriceType;
use Foresi\Invoicing\Contract\Quantity;
use Foresi\Invoicing\Contract\RateSummary;
use Foresi\Invoicing\Contract\SummaryLine;
use Foresi\Invoicing\Contract\TaxTreatment;
use Foresi\Invoicing\Contract\VatRegime;
use Foresi\Shared\Domain\Countries;
use Foresi\Shared\Domain\Currency;
use Foresi\Shared\Domain\Money;
use Foresi\Shared\Domain\MoneyFormat;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Writes an issued document as ISDOC 6.0.2 (isdoc.cz). The amounts are the stored
 * ones, and only the unit price with VAT, which is stored nowhere, comes from them:
 * rule A.3 of the standard lets the total win over it.
 *
 * Rounding of the total is PayableRoundingAmount alone, never a line or a subtotal.
 * A document on which no line carries VAT is not VATApplicable, and then no line is
 * (the Schematron of the standard). Otherwise, a line without a rate is not. The
 * order of the elements is the order of the XSD.
 *
 * Signs follow appendix A.6 of the standard: the amounts are positive, and a credit
 * note (type 2) and a correction of a tax document on payment (type 6) are "always
 * in positive amounts", their type saying that they subtract. Their stored amounts,
 * negative, are written with the opposite sign, so the totals are positive. A line
 * against the direction of its document (a minority, as a deducted deposit is on an
 * invoice) stays negative: its quantity is written positive and its unit price
 * carries the sign, so quantity times unit price is still the amount. A debit note
 * (type 3) is positive as stored. The PDF prints the signed amounts.
 *
 * A document in another currency has crowns as its local currency and its own as the
 * foreign one, and every amount twice: in its currency in the …Curr element, in crowns
 * in the plain one (the Schematron of the standard). The crowns of a subtotal are the
 * summary the document fixed in crowns when it was saved, so the file states the VAT
 * the firm reports; any other amount is itself times the rate, rounded half up. The
 * unit prices and the VAT of a line have no …Curr element and are in crowns.
 */
final readonly class IsdocWriter
{
    private const string NAMESPACE = 'http://isdoc.cz/namespace/2013';
    private const string VERSION = '6.0.2';
    private const string INVOICE = '1';
    private const string CREDIT_NOTE = '2';
    private const string DEBIT_NOTE = '3';
    private const string PAYMENT_TAX_DOCUMENT_CORRECTION = '6';
    private const string BANK_TRANSFER = '42';
    private const string REVERSE_CHARGE_WORDS = 'daň odvede zákazník';
    private const string EXEMPT_WORDS = 'Plnění je osvobozeno od daně.';
    private const string COUNTRY_NAME_LOCALE = 'cs';
    private const string HOME_CURRENCY = 'CZK';
    /** Everything XML 1.0 allows; anything else in a text would leave the file unreadable. */
    private const string NOT_XML = '/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u';

    public function __construct(
        #[Autowire(param: 'country.isdoc_issuing_system')]
        private string $issuingSystem = 'Foresi',
    ) {
    }

    public function write(IssuedDocument $document): string
    {
        $dom = new \DOMDocument('1.0', 'UTF-8');
        $dom->formatOutput = true;
        $root = $dom->createElementNS(self::NAMESPACE, 'Invoice');
        $root->setAttribute('version', self::VERSION);
        $dom->appendChild($root);

        $applicable = $this->isVatApplicable($document);
        $type = $this->documentType($document);
        $sign = self::CREDIT_NOTE === $type || self::PAYMENT_TAX_DOCUMENT_CORRECTION === $type ? -1 : 1;
        $this->add($root, 'DocumentType', $type);
        $this->add($root, 'ID', $document->number);
        $this->add($root, 'UUID', $document->id);
        $this->add($root, 'IssuingSystem', $this->issuingSystem);
        $this->add($root, 'IssueDate', $document->issueDate->format('Y-m-d'));
        if (VatRegime::Payer === $document->regime) {
            // Rule A.5: a document that is no tax document has no tax point.
            $this->add($root, 'TaxPointDate', ($document->taxPointDate ?? throw new \LogicException('Only a tax document is written as ISDOC.'))->format('Y-m-d'));
        }
        $this->add($root, 'VATApplicable', $this->flag($applicable));
        $this->add($root, 'ElectronicPossibilityAgreementReference', '');
        $note = $this->note($document);
        if ('' !== $note) {
            $this->add($root, 'Note', $note);
        }
        $rate = $this->foreignRate($document);
        if (null === $rate) {
            $this->add($root, 'LocalCurrencyCode', $document->currency->code());
            $this->add($root, 'CurrRate', '1');
        } else {
            $this->add($root, 'LocalCurrencyCode', self::HOME_CURRENCY);
            $this->add($root, 'ForeignCurrencyCode', $document->currency->code());
            $this->add($root, 'CurrRate', $rate);
        }
        $this->add($root, 'RefCurrRate', '1');
        $this->party($this->add($root, 'AccountingSupplierParty'), $document->issuer);
        $this->party($this->add($root, 'AccountingCustomerParty'), $document->customer);
        if ('' !== $document->orderNumber) {
            // SalesOrderID is required and is the supplier's own identifier: the customer's order number is the external one.
            $reference = $this->add($this->add($root, 'OrderReferences'), 'OrderReference');
            $this->add($reference, 'SalesOrderID', $document->number);
            $this->add($reference, 'ExternalOrderID', $document->orderNumber);
        }
        $this->originalDocument($root, $document);

        // Deducted advances are deposits in ISDOC, not lines: the lines are the supply (§A.6, §A.9).
        $supply = array_values(array_filter($document->lines, static fn (DocumentLine $line): bool => null === $line->deducts()));
        $lines = $this->add($root, 'InvoiceLines');
        foreach ($supply as $index => $line) {
            $this->line($lines, $line, $index + 1, $applicable, DocumentKind::CorrectionDocument === $document->kind, $sign, $rate);
        }
        $this->deposits($root, $document, $rate);
        $home = $this->taxTotal($root, $document, $supply, $sign, $rate);
        $payable = $this->monetaryTotal($root, $document, $supply, $sign, $rate, $home);
        $this->payment($root, $document, $payable);

        $xml = $dom->saveXML();
        \assert(false !== $xml);

        return $xml;
    }

    /**
     * A corrective tax document is a credit note below zero and a debit note
     * otherwise; one of a tax document on payment has a type of its own.
     */
    private function documentType(IssuedDocument $document): string
    {
        if (DocumentKind::CorrectionDocument !== $document->kind) {
            return self::INVOICE;
        }
        if (DocumentKind::PaymentTaxDocument === $this->corrected($document)->kind) {
            return self::PAYMENT_TAX_DOCUMENT_CORRECTION;
        }

        return $document->isCreditNote() ? self::CREDIT_NOTE : self::DEBIT_NOTE;
    }

    /**
     * Types 2, 3 and 6 must name the document they correct (the Schematron of the standard).
     */
    private function originalDocument(\DOMElement $root, IssuedDocument $document): void
    {
        if (DocumentKind::CorrectionDocument !== $document->kind) {
            return;
        }
        $corrected = $this->corrected($document);
        $reference = $this->add($this->add($root, 'OriginalDocumentReferences'), 'OriginalDocumentReference');
        $this->add($reference, 'ID', $corrected->number);
        $this->add($reference, 'IssueDate', $corrected->issueDate->format('Y-m-d'));
        $this->add($reference, 'UUID', $corrected->id);
    }

    private function corrected(IssuedDocument $document): CorrectedDocument
    {
        return $document->corrected ?? throw new \LogicException('A corrective tax document names the document it corrects.');
    }

    private function isVatApplicable(IssuedDocument $document): bool
    {
        return array_any($document->lines, static fn (DocumentLine $line): bool => !$line->vat()->isZero());
    }

    /**
     * Everything the document prints as text, and the words the Act asks for.
     */
    private function note(IssuedDocument $document): string
    {
        $parts = [$document->textBefore, $document->description, $document->textAfter];
        if (array_any($document->lines, static fn (DocumentLine $line): bool => TaxTreatment::ReverseCharge === $line->treatment())) {
            $parts[] = self::REVERSE_CHARGE_WORDS;
        }

        return implode("\n", array_filter($parts, static fn (string $part): bool => '' !== $part));
    }

    private function party(\DOMElement $parent, DocumentParty $party): void
    {
        $element = $this->add($parent, 'Party');
        $this->add($this->add($element, 'PartyIdentification'), 'ID', $party->registrationNumber ?? '');
        $this->add($this->add($element, 'PartyName'), 'Name', $party->name);

        $address = $this->add($element, 'PostalAddress');
        [$street, $building] = $this->street($party->address->street);
        $this->add($address, 'StreetName', $street);
        $this->add($address, 'BuildingNumber', $building);
        $this->add($address, 'CityName', $party->address->city);
        $this->add($address, 'PostalZone', $party->address->postalCode);
        $country = $this->add($address, 'Country');
        $this->add($country, 'IdentificationCode', $party->address->countryCode);
        $this->add($country, 'Name', Countries::name($party->address->countryCode, self::COUNTRY_NAME_LOCALE));

        if (null !== $party->vatId) {
            $scheme = $this->add($element, 'PartyTaxScheme');
            $this->add($scheme, 'CompanyID', $party->vatId);
            $this->add($scheme, 'TaxScheme', 'VAT');
        }
        if ('' !== $party->registerEntry) {
            $this->add($this->add($element, 'RegisterIdentification'), 'Preformatted', $party->registerEntry);
        }
        if ('' !== $party->phone || null !== $party->email) {
            $contact = $this->add($element, 'Contact');
            if ('' !== $party->phone) {
                $this->add($contact, 'Telephone', $party->phone);
            }
            if (null !== $party->email) {
                $this->add($contact, 'ElectronicMail', $party->email);
            }
        }
    }

    /**
     * The stored address has one street field and ISDOC two.
     *
     * @return array{string, string}
     */
    private function street(string $street): array
    {
        return 1 === preg_match('/^(.*\S)\s+(\d\S*)$/Du', $street, $parts) ? [$parts[1], $parts[2]] : [$street, ''];
    }

    /**
     * @param bool $correction a corrective document writes its quantities positive and its unit prices signed
     * @param int  $sign       -1 for a credit note and a correction of a tax document on payment (§A.6)
     */
    private function line(\DOMElement $parent, DocumentLine $line, int $number, bool $documentApplicable, bool $correction, int $sign, ?string $rate): void
    {
        $element = $this->add($parent, 'InvoiceLine');
        $this->add($element, 'ID', (string) $number);
        $stored = $line->quantity()->tenThousandths();
        $unitSign = $correction && $stored < 0 ? -$sign : $sign;
        $quantity = $this->add($element, 'InvoicedQuantity', ($correction ? Quantity::ofTenThousandths(abs($stored)) : $line->quantity())->toDecimal());
        if ('' !== $line->unit()) {
            $quantity->setAttribute('unitCode', $this->clean($line->unit()));
        }
        $this->pair($element, 'LineExtensionAmount', $this->signed($line->net(), $sign), $rate);
        $this->pair($element, 'LineExtensionAmountTaxInclusive', $this->signed($line->gross(), $sign), $rate);
        $this->add($element, 'LineExtensionTaxAmount', $this->amount($this->local($this->signed($line->vat(), $sign), $rate)));
        $this->add($element, 'UnitPrice', $this->amount($this->local($this->signed($line->unitNet(), $unitSign), $rate)));
        $this->add($element, 'UnitPriceTaxInclusive', $this->amount($this->local($this->signed($this->unitGross($line), $unitSign), $rate)));

        $category = $this->add($element, 'ClassifiedTaxCategory');
        $this->add($category, 'Percent', $line->rate()?->decimal() ?? '0.00');
        $this->add($category, 'VATCalculationMethod', PriceType::WithVat === $line->priceType() ? '1' : '0');
        $this->add($category, 'VATApplicable', $this->flag($documentApplicable && $line->rate() instanceof Percent));
        $code = $line->supplyCode();
        if (null !== $code) {
            $this->add($this->add($category, 'LocalReverseCharge'), 'LocalReverseChargeCode', $code);
        }

        if (0 < $line->discount()->basisPoints()) {
            $this->add($element, 'Note', \sprintf('Sleva %s %%', $this->percent($line)));
        }
        if (TaxTreatment::Exempt === $line->treatment()) {
            $this->add($element, 'VATNote', self::EXEMPT_WORDS);
        }
        $this->add($this->add($element, 'Item'), 'Description', $line->text());
    }

    private function unitGross(DocumentLine $line): Money
    {
        return $line->quantity()->isZero() ? $line->unitNet() : $line->gross()->dividedBy($line->quantity()->toDecimal());
    }

    private function percent(DocumentLine $line): string
    {
        return rtrim(rtrim($line->discount()->decimal(), '0'), '.');
    }

    /**
     * A paid advance without VAT once per advance; a tax document on payment once
     * per rate of it. Amounts are positive, though they are subtracted (§A.6).
     */
    private function deposits(\DOMElement $root, IssuedDocument $document, ?string $exchangeRate): void
    {
        $untaxed = [];
        $taxed = [];
        foreach ($document->lines as $line) {
            $id = $line->deducts();
            if (null === $id || !isset($document->deposits[$id])) {
                continue;
            }
            if ($document->deposits[$id]['taxed']) {
                $taxed[$id][$line->treatment()->value][(string) $line->rate()?->decimal()][] = $line;
            } else {
                $untaxed[$id][] = $line;
            }
        }
        if ([] !== $untaxed) {
            $element = $this->add($root, 'NonTaxedDeposits');
            foreach ($untaxed as $id => $lines) {
                $deposit = $this->add($element, 'NonTaxedDeposit');
                $this->add($deposit, 'ID', $document->deposits[$id]['number']);
                $this->add($deposit, 'VariableSymbol', $document->deposits[$id]['variableSymbol']);
                $this->pair($deposit, 'DepositAmount', $this->negated($this->sum($lines, 'gross', $document)), $exchangeRate);
            }
        }
        if ([] !== $taxed) {
            $element = $this->add($root, 'TaxedDeposits');
            foreach ($taxed as $id => $treatments) {
                foreach ($treatments as $rates) {
                    foreach ($rates as $rate => $lines) {
                        $deposit = $this->add($element, 'TaxedDeposit');
                        $this->add($deposit, 'ID', $document->deposits[$id]['number']);
                        $this->add($deposit, 'VariableSymbol', $document->deposits[$id]['variableSymbol']);
                        $this->pair($deposit, 'TaxableDepositAmount', $this->negated($this->sum($lines, 'net', $document)), $exchangeRate);
                        $this->pair($deposit, 'TaxInclusiveDepositAmount', $this->negated($this->sum($lines, 'gross', $document)), $exchangeRate);
                        $category = $this->add($deposit, 'ClassifiedTaxCategory');
                        $this->add($category, 'Percent', '' === $rate ? '0.00' : $rate);
                        $this->add($category, 'VATCalculationMethod', '1');
                        $this->add($category, 'VATApplicable', $this->flag('' !== $rate));
                    }
                }
            }
        }
    }

    /**
     * Per rate: the supply, what the tax documents on payments claimed already, and
     * the difference on which VAT is due now (§37a).
     *
     * @param list<DocumentLine> $supply
     *
     * @return array<string, Money>|null the crowns of the subtotals added up, for the totals of a document in another currency
     */
    private function taxTotal(\DOMElement $root, IssuedDocument $document, array $supply, int $sign, ?string $rate): ?array
    {
        $total = $this->add($root, 'TaxTotal');
        $domestic = array_any($document->lines, static fn (DocumentLine $line): bool => null !== $line->supplyCode());
        $applicable = $this->isVatApplicable($document);
        $zero = Money::ofMinor(0, $document->currency);
        $claimed = [];
        foreach ($this->summaries($this->taxedDeductions($document), $zero) as $summary) {
            $claimed[$this->key($summary)] = $summary;
        }
        $fixed = null === $rate ? [] : $this->homeSummaries($document, $rate);
        $home = null;
        $supplied = $this->summaries($supply, $zero);
        foreach ($supplied as $summary) {
            $home = $this->subtotal($total, $summary, $claimed[$this->key($summary)] ?? null, $applicable, $domestic, $sign, $rate, $fixed[$this->key($summary)] ?? null, $home);
            unset($claimed[$this->key($summary)]);
        }
        // An advance at a rate the supply no longer has: all of it claimed, a difference below zero.
        foreach ($claimed as $summary) {
            $home = $this->subtotal($total, new RateSummary($summary->treatment, $summary->rate, $zero, $zero, $zero), $summary, $applicable, $domestic, $sign, $rate, $fixed[$this->key($summary)] ?? null, $home);
        }
        $this->pair($total, 'TaxAmount', $this->signed($document->vat, $sign), $rate, $home['differenceVat'] ?? null);

        return $home;
    }

    /**
     * The summaries the document fixed in crowns, by treatment and rate; converted
     * here only for a document saved before it fixed them.
     *
     * @return array<string, RateSummary>
     */
    private function homeSummaries(IssuedDocument $document, string $rate): array
    {
        $stored = $document->homeSummaries;
        $summaries = null !== $stored && ([] === $stored || Currency::of(self::HOME_CURRENCY) === $stored[0]->base->currency())
            ? $stored
            : array_map(fn (RateSummary $summary): RateSummary => new RateSummary($summary->treatment, $summary->rate, $this->local($summary->base, $rate), $this->local($summary->vat, $rate), $this->local($summary->gross, $rate)), $document->summaries);
        $keyed = [];
        foreach ($summaries as $summary) {
            $keyed[$this->key($summary)] = $summary;
        }

        return $keyed;
    }

    /**
     * The crowns of a document in another currency: the difference is the summary fixed
     * in crowns, what was claimed is converted, and the supply is the two added up, so
     * the subtotal adds up in crowns as it does in its own currency.
     *
     * @param RateSummary|null          $claimed the deduction lines at the rate, negative as they are stored
     * @param RateSummary|null          $fixed   the summary of the rate in crowns, as the document stores it
     * @param array<string, Money>|null $home    the crowns of the subtotals so far
     *
     * @return array<string, Money>|null the crowns of the subtotals with this one added
     */
    private function subtotal(\DOMElement $total, RateSummary $stored, ?RateSummary $claimed, bool $documentApplicable, bool $domesticReverseCharge, int $sign, ?string $rate, ?RateSummary $fixed, ?array $home): ?array
    {
        $summary = new RateSummary($stored->treatment, $stored->rate, $this->signed($stored->base, $sign), $this->signed($stored->vat, $sign), $this->signed($stored->gross, $sign));
        $element = $this->add($total, 'TaxSubTotal');
        $zero = '0.00';
        $none = Money::ofMinor(0, $summary->base->currency());
        $supplied = ['Taxable' => $summary->base, 'Tax' => $summary->vat, 'TaxInclusive' => $summary->gross];
        $claims = $claimed instanceof RateSummary
            ? ['Taxable' => $this->negated($claimed->base), 'Tax' => $this->negated($claimed->vat), 'TaxInclusive' => $this->negated($claimed->gross)]
            : ['Taxable' => $none, 'Tax' => $none, 'TaxInclusive' => $none];
        $difference = ['Taxable' => $summary->base->minus($claims['Taxable']), 'Tax' => $summary->vat->minus($claims['Tax']), 'TaxInclusive' => $summary->gross->minus($claims['TaxInclusive'])];
        $amounts = ['supplied' => $supplied, 'claimed' => $claims, 'difference' => $difference];
        $local = null;
        if (null !== $rate) {
            $claimedLocal = array_map(fn (Money $amount): Money => $this->local($amount, $rate), $claims);
            $differenceLocal = $fixed instanceof RateSummary
                ? ['Taxable' => $this->signed($fixed->base, $sign), 'Tax' => $this->signed($fixed->vat, $sign), 'TaxInclusive' => $this->signed($fixed->gross, $sign)]
                : array_map(fn (Money $amount): Money => $this->local($amount, $rate), $difference);
            $local = [
                'supplied' => ['Taxable' => $differenceLocal['Taxable']->plus($claimedLocal['Taxable']), 'Tax' => $differenceLocal['Tax']->plus($claimedLocal['Tax']), 'TaxInclusive' => $differenceLocal['TaxInclusive']->plus($claimedLocal['TaxInclusive'])],
                'claimed' => $claimedLocal,
                'difference' => $differenceLocal,
            ];
        }
        // The order of the XSD: the supply, what was claimed, the difference, each as base, VAT and total.
        foreach (['' => 'supplied', 'AlreadyClaimed' => 'claimed', 'Difference' => 'difference'] as $prefix => $part) {
            foreach ($amounts[$part] as $name => $amount) {
                $this->pair($element, $prefix.$name.'Amount', $amount, $rate, $local[$part][$name] ?? null);
            }
        }

        $category = $this->add($element, 'TaxCategory');
        $this->add($category, 'Percent', $summary->rate?->decimal() ?? $zero);
        $this->add($category, 'VATApplicable', $this->flag($documentApplicable && $summary->rate instanceof Percent));
        if ($domesticReverseCharge && TaxTreatment::ReverseCharge === $summary->treatment) {
            $this->add($category, 'LocalReverseChargeFlag', 'true');
        }
        if (null === $local) {
            return null;
        }
        $sums = [
            'suppliedNet' => $local['supplied']['Taxable'], 'suppliedGross' => $local['supplied']['TaxInclusive'],
            'claimedNet' => $local['claimed']['Taxable'], 'claimedGross' => $local['claimed']['TaxInclusive'],
            'differenceNet' => $local['difference']['Taxable'], 'differenceVat' => $local['difference']['Tax'], 'differenceGross' => $local['difference']['TaxInclusive'],
        ];

        foreach ($home ?? [] as $name => $sum) {
            $sums[$name] = $sum->plus($sums[$name]);
        }

        return $sums;
    }

    /**
     * DifferenceTaxInclusiveAmount + PayableRoundingAmount - PaidDepositsAmount = PayableAmount (§A.6 b).
     *
     * In crowns the same equation holds: the totals are the crowns of the subtotals
     * added up, and the payable follows from them.
     *
     * @param list<DocumentLine>        $supply
     * @param array<string, Money>|null $home   the crowns of the subtotals added up
     *
     * @return Money the payable in crowns, as PayableAmount states it
     */
    private function monetaryTotal(\DOMElement $root, IssuedDocument $document, array $supply, int $sign, ?string $rate, ?array $home): Money
    {
        $total = $this->add($root, 'LegalMonetaryTotal');
        $taxed = $this->taxedDeductions($document);
        $claimedNet = $this->negated($this->sum($taxed, 'net', $document));
        $claimedGross = $this->negated($this->sum($taxed, 'gross', $document));
        $supplyNet = $this->signed($this->sum($supply, 'net', $document), $sign);
        $supplyGross = $this->signed($this->sum($supply, 'gross', $document), $sign);
        $untaxed = array_values(array_filter($document->lines, static fn (DocumentLine $line): bool => null !== $line->deducts() && !($document->deposits[$line->deducts()]['taxed'] ?? false)));
        $rounding = $this->signed($document->rounding, $sign);
        $paid = $this->negated($this->sum($untaxed, 'gross', $document));
        $local = null;
        if (null !== $rate) {
            $zero = Money::ofMinor(0, Currency::of(self::HOME_CURRENCY));
            $local = $home ?? ['suppliedNet' => $zero, 'suppliedGross' => $zero, 'claimedNet' => $zero, 'claimedGross' => $zero, 'differenceNet' => $zero, 'differenceGross' => $zero];
            $local['rounding'] = $this->local($rounding, $rate);
            $local['paid'] = $this->local($paid, $rate);
            $local['payable'] = $local['differenceGross']->plus($local['rounding'])->minus($local['paid']);
        }
        $this->pair($total, 'TaxExclusiveAmount', $supplyNet, $rate, $local['suppliedNet'] ?? null, false);
        $this->pair($total, 'TaxInclusiveAmount', $supplyGross, $rate, $local['suppliedGross'] ?? null, false);
        $this->pair($total, 'AlreadyClaimedTaxExclusiveAmount', $claimedNet, $rate, $local['claimedNet'] ?? null, false);
        $this->pair($total, 'AlreadyClaimedTaxInclusiveAmount', $claimedGross, $rate, $local['claimedGross'] ?? null, false);
        $this->pair($total, 'DifferenceTaxExclusiveAmount', $supplyNet->minus($claimedNet), $rate, $local['differenceNet'] ?? null, false);
        $this->pair($total, 'DifferenceTaxInclusiveAmount', $supplyGross->minus($claimedGross), $rate, $local['differenceGross'] ?? null, false);
        $this->pair($total, 'PayableRoundingAmount', $rounding, $rate, $local['rounding'] ?? null, false);
        $this->pair($total, 'PaidDepositsAmount', $paid, $rate, $local['paid'] ?? null, false);
        $payable = $this->signed($document->payable, $sign);
        $this->pair($total, 'PayableAmount', $payable, $rate, $local['payable'] ?? null, false);

        return $local['payable'] ?? $payable;
    }

    /**
     * @return list<DocumentLine> the lines that deduct a tax document on payment
     */
    private function taxedDeductions(IssuedDocument $document): array
    {
        return array_values(array_filter($document->lines, static fn (DocumentLine $line): bool => null !== $line->deducts() && ($document->deposits[$line->deducts()]['taxed'] ?? false)));
    }

    /**
     * @param list<DocumentLine> $lines
     *
     * @return list<RateSummary>
     */
    private function summaries(array $lines, Money $zero): array
    {
        return RateSummary::of(array_map(static fn (DocumentLine $line): SummaryLine => new SummaryLine($line->treatment(), $line->rate(), new LineAmounts($line->unitNet(), $line->net(), $line->vat(), $line->gross())), $lines), $zero);
    }

    private function key(RateSummary $summary): string
    {
        return $summary->treatment->value.'|'.($summary->rate?->basisPoints() ?? '-');
    }

    /**
     * @param list<DocumentLine> $lines
     * @param 'net'|'gross'      $amount
     */
    private function sum(array $lines, string $amount, IssuedDocument $document): Money
    {
        $sum = Money::ofMinor(0, $document->currency);
        foreach ($lines as $line) {
            $sum = $sum->plus('net' === $amount ? $line->net() : $line->gross());
        }

        return $sum;
    }

    private function negated(Money $money): Money
    {
        return Money::ofMinor(-$money->minor(), $money->currency());
    }

    /**
     * @param int $sign -1 turns a stored amount of a credit note into the positive one of the file (§A.6)
     */
    private function signed(Money $money, int $sign): Money
    {
        return 1 === $sign ? $money : $this->negated($money);
    }

    /**
     * Rule A.13: PaymentMeans tell the recipient to pay, which only a bank account asks of them.
     */
    private function payment(\DOMElement $root, IssuedDocument $document, Money $payable): void
    {
        if (PaymentMethod::BankTransfer !== $document->paymentMethod) {
            return;
        }
        $payment = $this->add($this->add($root, 'PaymentMeans'), 'Payment');
        // In crowns, as every amount without a twin ending in Curr is (XSD 6.0.2): the schema has no PaidAmountCurr.
        $this->add($payment, 'PaidAmount', $this->amount($payable));
        $this->add($payment, 'PaymentMeansCode', self::BANK_TRANSFER);

        $iban = $document->bankAccount ?? '';
        $account = CzechBankAccount::partsOf($iban);
        $details = $this->add($payment, 'Details');
        $this->add($details, 'PaymentDueDate', $document->dueDate->format('Y-m-d'));
        $this->add($details, 'ID', $account['number'] ?? '');
        $this->add($details, 'BankCode', $account['bankCode'] ?? '');
        $this->add($details, 'Name', CzechBanks::nameOf($account['bankCode'] ?? ''));
        $this->add($details, 'IBAN', $iban);
        $this->add($details, 'BIC', CzechBanks::bicOf($account['bankCode'] ?? ''));
        if ('' !== $document->variableSymbol) {
            $this->add($details, 'VariableSymbol', $document->variableSymbol);
        }
        if ('' !== $document->constantSymbol) {
            $this->add($details, 'ConstantSymbol', $document->constantSymbol);
        }
    }

    /**
     * The rate of a document in another currency, null for one in crowns.
     */
    private function foreignRate(IssuedDocument $document): ?string
    {
        return Currency::of(self::HOME_CURRENCY) === $document->currency ? null : $document->exchangeRate;
    }

    /**
     * An amount of a document in crowns as it is, and of one in another currency twice:
     * in that currency in the …Curr element, in crowns in the plain one. The XSD puts
     * the …Curr element first, except in the monetary total.
     *
     * @param Money|null $local the crowns where they are fixed or added up; the amount times the rate otherwise
     */
    private function pair(\DOMElement $parent, string $name, Money $amount, ?string $rate, ?Money $local = null, bool $foreignFirst = true): void
    {
        if (null === $rate) {
            $this->add($parent, $name, $this->amount($amount));

            return;
        }
        $local ??= $this->local($amount, $rate);
        if ($foreignFirst) {
            $this->add($parent, $name.'Curr', $this->amount($amount));
            $this->add($parent, $name, $this->amount($local));
        } else {
            $this->add($parent, $name, $this->amount($local));
            $this->add($parent, $name.'Curr', $this->amount($amount));
        }
    }

    /**
     * An amount in crowns: itself times the rate, rounded half up to the haléř, as the
     * document fixed its summaries; an amount of a document in crowns stays as it is.
     */
    private function local(Money $amount, ?string $rate): Money
    {
        if (null === $rate) {
            return $amount;
        }

        return $amount->convertedTo(Currency::of(self::HOME_CURRENCY), $rate);
    }

    private function add(\DOMElement $parent, string $name, ?string $value = null): \DOMElement
    {
        $document = $parent->ownerDocument;
        \assert($document instanceof \DOMDocument);
        $element = $document->createElementNS(self::NAMESPACE, $name);
        if (null !== $value && '' !== $value) {
            $element->appendChild($document->createTextNode($this->clean($value)));
        }
        $parent->appendChild($element);

        return $element;
    }

    private function clean(string $text): string
    {
        return (string) preg_replace(self::NOT_XML, '', $text);
    }

    private function flag(bool $value): string
    {
        return $value ? 'true' : 'false';
    }

    private function amount(Money $money): string
    {
        return MoneyFormat::decimal($money);
    }
}
