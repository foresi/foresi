<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Country\Integration\Invoicing\Europe;

use Foresi\Invoicing\Contract\DocumentKind;
use Foresi\Invoicing\Contract\DocumentLine;
use Foresi\Invoicing\Contract\DocumentParty;
use Foresi\Invoicing\Contract\IssuedDocument;
use Foresi\Invoicing\Contract\PaymentMethod;
use Foresi\Invoicing\Contract\PriceType;
use Foresi\Invoicing\Contract\Quantity;
use Foresi\Invoicing\Contract\VatRegime;
use Foresi\Shared\Domain\Money;
use Foresi\Shared\Domain\MoneyFormat;

/**
 * Writes an issued document as a UBL 2.1 Invoice or CreditNote of Peppol BIS Billing
 * 3.0 (docs.peppol.eu/poacc/billing/3.0/). PeppolBisFile decides which documents it can
 * write. The amounts are the stored ones; the totals add them up as the rules of EN
 * 16931 ask (BR-CO-10, 13, 15, 16). The order of the elements is the order of the XSD,
 * and an element without a value is left out (PEPPOL-EN16931-R008).
 *
 * A corrective document below zero is a CreditNote (381), whose type says it subtracts,
 * so its amounts are written with the opposite sign; any other is an Invoice of type
 * 383. Both name the document they correct. Neither 384 nor 326 may be used: BIS keeps
 * them for a country pair.
 *
 * A tax document on payment that an invoice deducts is a line below zero: a negative
 * quantity at a positive price (BR-27). An advance on which no VAT arose is the prepaid
 * amount instead, as it lowers what is to pay and not the supply. A discount is in the
 * net price, with the price before it beside it where the two are exact.
 *
 * The VAT in the currency of accounting (TaxCurrencyCode) is not written: a document
 * holds no amounts in the home currency.
 */
final readonly class PeppolBisWriter
{
    private const string INVOICE_NAMESPACE = 'urn:oasis:names:specification:ubl:schema:xsd:Invoice-2';
    private const string CREDIT_NOTE_NAMESPACE = 'urn:oasis:names:specification:ubl:schema:xsd:CreditNote-2';
    private const string CAC = 'urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2';
    private const string CBC = 'urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2';
    private const string CUSTOMIZATION = 'urn:cen.eu:en16931:2017#compliant#urn:fdc:peppol.eu:2017:poacc:billing:3.0';
    private const string PROFILE = 'urn:fdc:peppol.eu:2017:poacc:billing:01:1.0';

    /** UNCL1001. */
    private const string INVOICE = '380';
    private const string CREDIT_NOTE = '381';
    private const string DEBIT_NOTE = '383';

    /** UNCL4461. */
    private const string CASH = '10';
    private const string CREDIT_TRANSFER = '30';
    private const string CARD = '48';
    private const string SEPA_CREDIT_TRANSFER = '58';

    /** Decimals of a price that is a quotient: at the largest quantity, 10^9, it is still exact to a hundredth. */
    private const int PRICE_DECIMALS = 12;

    /** Everything XML 1.0 allows; anything else in a text would leave the file unreadable. */
    private const string NOT_XML = '/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u';

    public function __construct(private UnitCodes $units)
    {
    }

    /**
     * The lines of the file: all but the ones that deduct an advance without VAT.
     *
     * @return list<DocumentLine>
     */
    public static function supplied(IssuedDocument $document): array
    {
        return array_values(array_filter($document->lines, static fn (DocumentLine $line): bool => !self::isPrepayment($line, $document)));
    }

    public function write(IssuedDocument $document, PeppolAddress $seller, PeppolAddress $buyer): string
    {
        $credit = $document->isCreditNote();
        $sign = $credit ? -1 : 1;
        $subject = array_any(self::supplied($document), static fn (DocumentLine $line): bool => VatCategory::NotSubject !== VatCategory::of($line, $document->regime));

        $dom = new \DOMDocument('1.0', 'UTF-8');
        $dom->formatOutput = true;
        $root = $dom->createElementNS($credit ? self::CREDIT_NOTE_NAMESPACE : self::INVOICE_NAMESPACE, $credit ? 'CreditNote' : 'Invoice');
        $dom->appendChild($root);
        $root->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:cac', self::CAC);
        $root->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:cbc', self::CBC);

        $this->header($root, $document, $credit);
        $this->value($this->group($root, 'OrderReference'), 'ID', $this->orderReference($document));
        $this->billingReference($root, $document);
        $this->party($this->group($root, 'AccountingSupplierParty'), $document->issuer, $seller, $subject, $document->issuer->registerEntry);
        $this->party($this->group($root, 'AccountingCustomerParty'), $document->customer, $buyer, $subject);
        if (!$credit) {
            $this->paymentMeans($root, $document);
        }
        $this->taxTotal($root, $document, $sign);
        $this->monetaryTotal($root, $document, $sign);
        foreach (self::supplied($document) as $index => $line) {
            $this->line($root, $document, $line, $index + 1, $credit, $sign);
        }

        $xml = $dom->saveXML();
        \assert(false !== $xml);

        return $xml;
    }

    private static function isPrepayment(DocumentLine $line, IssuedDocument $document): bool
    {
        $deducted = $line->deducts();

        return null !== $deducted && !($document->deposits[$deducted]['taxed'] ?? false);
    }

    /**
     * The two roots order the type and the dates apart, and a CreditNote has no due date.
     */
    private function header(\DOMElement $root, IssuedDocument $document, bool $credit): void
    {
        $taxPoint = VatRegime::Payer === $document->regime ? $document->taxPointDate?->format('Y-m-d') ?? '' : '';
        $type = match (true) {
            $credit => self::CREDIT_NOTE,
            DocumentKind::CorrectionDocument === $document->kind => self::DEBIT_NOTE,
            default => self::INVOICE,
        };
        $this->value($root, 'CustomizationID', self::CUSTOMIZATION);
        $this->value($root, 'ProfileID', self::PROFILE);
        $this->value($root, 'ID', $document->number);
        $this->value($root, 'IssueDate', $document->issueDate->format('Y-m-d'));
        if ($credit) {
            $this->value($root, 'TaxPointDate', $taxPoint);
            $this->value($root, 'CreditNoteTypeCode', $type);
            $this->value($root, 'Note', $this->note($document));
        } else {
            $this->value($root, 'DueDate', $document->dueDate->format('Y-m-d'));
            $this->value($root, 'InvoiceTypeCode', $type);
            $this->value($root, 'Note', $this->note($document));
            $this->value($root, 'TaxPointDate', $taxPoint);
        }
        $this->value($root, 'DocumentCurrencyCode', $document->currency->code());
    }

    /**
     * Everything the document prints as text, in the one note BIS allows (PEPPOL-EN16931-R002).
     */
    private function note(IssuedDocument $document): string
    {
        return implode("\n", array_filter(
            [$document->correctionReason ?? '', $document->textBefore, $document->description, $document->textAfter],
            static fn (string $part): bool => '' !== trim($part),
        ));
    }

    /**
     * A document needs a reference of the buyer or an order (PEPPOL-EN16931-R003), and an
     * invoice without an order has neither: its own number stands in, as in Odoo.
     */
    private function orderReference(IssuedDocument $document): string
    {
        return '' !== trim($document->orderNumber) ? $document->orderNumber : $document->number;
    }

    private function billingReference(\DOMElement $root, IssuedDocument $document): void
    {
        if (DocumentKind::CorrectionDocument !== $document->kind) {
            return;
        }
        $corrected = $document->corrected ?? throw new \LogicException('A corrective tax document names the document it corrects.');
        $reference = $this->group($this->group($root, 'BillingReference'), 'InvoiceDocumentReference');
        $this->value($reference, 'ID', $corrected->number);
        $this->value($reference, 'IssueDate', $corrected->issueDate->format('Y-m-d'));
    }

    /**
     * @param bool   $subject   whether the document is subject to VAT; outside it, no VAT number is written (BR-O-02)
     * @param string $legalForm the entry in a register, of the seller only
     */
    private function party(\DOMElement $parent, DocumentParty $party, PeppolAddress $address, bool $subject, string $legalForm = ''): void
    {
        $element = $this->group($parent, 'Party');
        $this->value($element, 'EndpointID', $address->id, ['schemeID' => $address->scheme]);

        $postal = $this->group($element, 'PostalAddress');
        $this->value($postal, 'StreetName', $party->address->street);
        $this->value($postal, 'CityName', $party->address->city);
        $this->value($postal, 'PostalZone', $party->address->postalCode);
        $this->value($this->group($postal, 'Country'), 'IdentificationCode', $party->address->countryCode);

        if ($subject && '' !== trim($party->vatId ?? '')) {
            $scheme = $this->group($element, 'PartyTaxScheme');
            $this->value($scheme, 'CompanyID', $party->vatId ?? '');
            $this->vat($scheme);
        }

        $entity = $this->group($element, 'PartyLegalEntity');
        $this->value($entity, 'RegistrationName', $party->name);
        $this->value($entity, 'CompanyID', $party->registrationNumber ?? '');
        $this->value($entity, 'CompanyLegalForm', $legalForm);

        if ('' !== trim($party->phone) || '' !== trim($party->email ?? '')) {
            $contact = $this->group($element, 'Contact');
            $this->value($contact, 'Telephone', $party->phone);
            $this->value($contact, 'ElectronicMail', $party->email ?? '');
        }
    }

    /**
     * How to pay a document that asks for money. A transfer needs the account (BR-61),
     * so without one nothing is said.
     */
    private function paymentMeans(\DOMElement $root, IssuedDocument $document): void
    {
        $iban = strtoupper((string) preg_replace('/\s+/', '', $document->bankAccount ?? ''));
        $code = match ($document->paymentMethod) {
            PaymentMethod::BankTransfer => 'EUR' === $document->currency->code() ? self::SEPA_CREDIT_TRANSFER : self::CREDIT_TRANSFER,
            PaymentMethod::Cash => self::CASH,
            PaymentMethod::Card => self::CARD,
        };
        $transfer = PaymentMethod::BankTransfer === $document->paymentMethod;
        if (0 >= $document->payable->minor() || ($transfer && '' === $iban)) {
            return;
        }
        $means = $this->group($root, 'PaymentMeans');
        $this->value($means, 'PaymentMeansCode', $code);
        $this->value($means, 'PaymentID', '' === $document->variableSymbol ? $document->number : $document->variableSymbol);
        if ($transfer) {
            $this->value($this->group($means, 'PayeeFinancialAccount'), 'ID', $iban);
        }
    }

    /**
     * One subtotal per category and rate, of the stored amounts of their lines.
     */
    private function taxTotal(\DOMElement $root, IssuedDocument $document, int $sign): void
    {
        $zero = Money::ofMinor(0, $document->currency);
        /** @var array<string, array{category: VatCategory, percent: ?string, net: Money, vat: Money}> $groups */
        $groups = [];
        foreach (self::supplied($document) as $line) {
            $category = VatCategory::of($line, $document->regime);
            $percent = $category->percent($line);
            $key = $category->value.'|'.$percent;
            $groups[$key] ??= ['category' => $category, 'percent' => $percent, 'net' => $zero, 'vat' => $zero];
            $groups[$key]['net'] = $groups[$key]['net']->plus($line->net());
            $groups[$key]['vat'] = $groups[$key]['vat']->plus($line->vat());
        }

        $total = $this->group($root, 'TaxTotal');
        $this->amount($total, 'TaxAmount', $this->sum($document, 'vat', $sign));
        foreach ($groups as $group) {
            $subtotal = $this->group($total, 'TaxSubtotal');
            $this->amount($subtotal, 'TaxableAmount', $this->signed($group['net'], $sign));
            $this->amount($subtotal, 'TaxAmount', $this->signed($group['vat'], $sign));
            $category = $this->group($subtotal, 'TaxCategory');
            $this->value($category, 'ID', $group['category']->value);
            $this->value($category, 'Percent', $group['percent'] ?? '');
            $this->value($category, 'TaxExemptionReasonCode', $group['category']->exemptionCode() ?? '');
            $this->value($category, 'TaxExemptionReason', $group['category']->exemptionReason() ?? '');
            $this->vat($category);
        }
    }

    private function monetaryTotal(\DOMElement $root, IssuedDocument $document, int $sign): void
    {
        $net = $this->sum($document, 'net', $sign);
        $prepaid = Money::ofMinor(0, $document->currency);
        foreach ($document->lines as $line) {
            if (self::isPrepayment($line, $document)) {
                $prepaid = $prepaid->minus($this->signed($line->gross(), $sign));
            }
        }

        $total = $this->group($root, 'LegalMonetaryTotal');
        $this->amount($total, 'LineExtensionAmount', $net);
        $this->amount($total, 'TaxExclusiveAmount', $net);
        $this->amount($total, 'TaxInclusiveAmount', $net->plus($this->sum($document, 'vat', $sign)));
        if (!$prepaid->isZero()) {
            $this->amount($total, 'PrepaidAmount', $prepaid);
        }
        if (!$document->rounding->isZero()) {
            $this->amount($total, 'PayableRoundingAmount', $this->signed($document->rounding, $sign));
        }
        $this->amount($total, 'PayableAmount', $this->signed($document->payable, $sign));
    }

    private function line(\DOMElement $root, IssuedDocument $document, DocumentLine $line, int $number, bool $credit, int $sign): void
    {
        $net = $this->signed($line->net(), $sign);
        $stored = abs($line->quantity()->tenThousandths());
        $quantity = Quantity::ofTenThousandths($net->isNegative() ? -$stored : $stored);

        $element = $this->group($root, $credit ? 'CreditNoteLine' : 'InvoiceLine');
        $this->value($element, 'ID', (string) $number);
        $this->value($element, $credit ? 'CreditedQuantity' : 'InvoicedQuantity', $this->trimmed($quantity->toDecimal()), ['unitCode' => $this->units->of($line->unit())]);
        $this->amount($element, 'LineExtensionAmount', $net);

        $item = $this->group($element, 'Item');
        $name = trim((string) preg_replace('/\s+/u', ' ', $this->clean($line->text())));
        $this->value($item, 'Name', '' === $name ? $document->number : $name);
        $category = VatCategory::of($line, $document->regime);
        $classified = $this->group($item, 'ClassifiedTaxCategory');
        $this->value($classified, 'ID', $category->value);
        $this->value($classified, 'Percent', $category->percent($line) ?? '');
        $this->vat($classified);

        $this->price($this->group($element, 'Price'), $line);
    }

    /**
     * The stored price of one unit where it times the quantity is the amount of the line
     * to the hundredth, else the quotient, so that PEPPOL-EN16931-R120 holds for any
     * quantity. Never below zero (BR-27): the quantity carries the sign of the line.
     */
    private function price(\DOMElement $price, DocumentLine $line): void
    {
        $unit = $this->absolute($line->unitNet());
        $quantity = abs($line->quantity()->tenThousandths());
        $exact = $unit->multipliedBy(Quantity::ofTenThousandths($quantity)->toDecimal())->equals($this->absolute($line->net()));
        $currency = ['currencyID' => $line->net()->currency()->code()];
        $this->value($price, 'PriceAmount', $exact ? MoneyFormat::decimal($unit) : $this->quotient($this->absolute($line->net()), $quantity), $currency);

        $before = $this->absolute($line->price());
        if ($exact && 0 < $line->discount()->basisPoints() && PriceType::WithVat !== $line->priceType() && $before->minor() > $unit->minor()) {
            // PEPPOL-EN16931-R046: the net price is exactly the gross one less the discount.
            $allowance = $this->group($price, 'AllowanceCharge');
            $this->value($allowance, 'ChargeIndicator', 'false');
            $this->value($allowance, 'Amount', MoneyFormat::decimal($before->minus($unit)), $currency);
            $this->value($allowance, 'BaseAmount', MoneyFormat::decimal($before), $currency);
        }
    }

    /**
     * Long division in whole numbers, cut after PRICE_DECIMALS: an amount has at most
     * twelve digits and a quantity thirteen, so every step fits.
     */
    private function quotient(Money $amount, int $tenThousandths): string
    {
        $divisor = $tenThousandths * MoneyFormat::factor($amount->currency());
        $remainder = $amount->minor() * 10_000;
        $digits = '';
        $whole = intdiv($remainder, $divisor);
        for ($index = 0; $index < self::PRICE_DECIMALS; ++$index) {
            $remainder = ($remainder % $divisor) * 10;
            $digits .= intdiv($remainder, $divisor);
        }

        return $this->trimmed($whole.'.'.$digits);
    }

    private function trimmed(string $decimal): string
    {
        return rtrim(rtrim($decimal, '0'), '.');
    }

    /**
     * @param 'net'|'vat' $amount
     */
    private function sum(IssuedDocument $document, string $amount, int $sign): Money
    {
        $sum = Money::ofMinor(0, $document->currency);
        foreach (self::supplied($document) as $line) {
            $sum = $sum->plus('net' === $amount ? $line->net() : $line->vat());
        }

        return $this->signed($sum, $sign);
    }

    /**
     * @param int $sign -1 turns a stored amount of a credit note into the one of the file
     */
    private function signed(Money $money, int $sign): Money
    {
        return Money::ofMinor($sign * $money->minor(), $money->currency());
    }

    private function absolute(Money $money): Money
    {
        return Money::ofMinor(abs($money->minor()), $money->currency());
    }

    private function vat(\DOMElement $parent): void
    {
        $this->value($this->group($parent, 'TaxScheme'), 'ID', 'VAT');
    }

    private function amount(\DOMElement $parent, string $name, Money $money): void
    {
        $this->value($parent, $name, MoneyFormat::decimal($money), ['currencyID' => $money->currency()->code()]);
    }

    private function group(\DOMElement $parent, string $name): \DOMElement
    {
        return $this->append($parent, self::CAC, 'cac:'.$name);
    }

    /**
     * @param array<string, string> $attributes
     */
    private function value(\DOMElement $parent, string $name, string $value, array $attributes = []): void
    {
        $value = trim($this->clean($value));
        if ('' === $value) {
            return;
        }
        $element = $this->append($parent, self::CBC, 'cbc:'.$name);
        foreach ($attributes as $attribute => $text) {
            $element->setAttribute($attribute, $text);
        }
        $element->appendChild(new \DOMText($value));
    }

    private function append(\DOMElement $parent, string $namespace, string $name): \DOMElement
    {
        $document = $parent->ownerDocument;
        \assert($document instanceof \DOMDocument);
        $element = $document->createElementNS($namespace, $name);
        $parent->appendChild($element);

        return $element;
    }

    private function clean(string $text): string
    {
        return (string) preg_replace(self::NOT_XML, '', $text);
    }
}
