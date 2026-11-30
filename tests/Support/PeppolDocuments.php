<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Support;

use Foresi\Invoicing\Contract\CorrectedDocument;
use Foresi\Invoicing\Contract\DocumentKind;
use Foresi\Invoicing\Contract\DocumentLanguage;
use Foresi\Invoicing\Contract\DocumentLine;
use Foresi\Invoicing\Contract\DocumentParty;
use Foresi\Invoicing\Contract\IssuedDocument;
use Foresi\Invoicing\Contract\PaymentMethod;
use Foresi\Invoicing\Contract\Percent;
use Foresi\Invoicing\Contract\PriceType;
use Foresi\Invoicing\Contract\Quantity;
use Foresi\Invoicing\Contract\TaxTreatment;
use Foresi\Invoicing\Contract\TotalRounding;
use Foresi\Invoicing\Contract\VatRegime;
use Foresi\Party\Domain\Address;
use Foresi\Shared\Domain\Currency;
use Foresi\Shared\Domain\Money;

/**
 * Issued documents for the Peppol file: PHPUnit checks their XML against the XSD, and
 * bin/validate-peppol against the Schematron rules.
 */
final class PeppolDocuments
{
    public const string CUSTOMER = '019a0000-0000-7000-8000-0000000000c1';
    public const string IBAN = 'CZ6508000000192000145399';
    private const string TAX_DOCUMENT = '019a0000-0000-7000-8000-0000000000d1';
    private const string ADVANCE = '019a0000-0000-7000-8000-0000000000d2';

    /**
     * Every document that has a file, by the name of the case.
     *
     * @return array<string, IssuedDocument>
     */
    public static function all(): array
    {
        return [
            'invoice' => self::invoice(),
            'credit-note' => self::creditNote(),
            'credit-note-with-an-added-line' => self::creditNote([
                self::line('-2', '1000.00'),
                self::line('1', '300.00', text: 'Added work'),
            ], '-0.30'),
            'debit-note' => self::debitNote(),
            'correction-of-nothing-to-pay' => self::debitNote([self::line('1', '100.00'), self::line('-1', '100.00')]),
            'correction-of-a-tax-document-on-payment' => self::document(
                [self::line('-1', '1000.00')],
                kind: DocumentKind::CorrectionDocument,
                corrected: new CorrectedDocument(self::TAX_DOCUMENT, DocumentKind::PaymentTaxDocument, 'D820260001', new \DateTimeImmutable('2026-10-01')),
            ),
            'reverse-charge' => self::reverseCharge(),
            'reverse-charge-with-a-registration-number-only' => self::document([self::line('1', '1000.00', treatment: TaxTreatment::ReverseCharge)], customer: self::customer(vatId: null)),
            'exempt' => self::document([self::line('1', '1000.00', treatment: TaxTreatment::Exempt)]),
            'zero-rate' => self::document([self::line('1', '1000.00', rate: '0')]),
            'outside-vat' => self::outsideVat(),
            'outside-vat-of-a-payer' => self::document([self::line('1', '1000.00', treatment: TaxTreatment::NotApplicable)]),
            'two-rates' => self::document([self::line('1', '1000.00'), self::line('3', '33.33', rate: '12'), self::line('2', '10.01')]),
            'every-category' => self::document([
                self::line('1', '1000.00'),
                self::line('1', '500.00', rate: '0'),
                self::line('1', '200.00', treatment: TaxTreatment::ReverseCharge),
                self::line('1', '100.00', treatment: TaxTreatment::Exempt),
            ]),
            'taxed-deposit' => self::taxedDeposit(),
            'untaxed-deposit' => self::untaxedDeposit(),
            'settled-by-deposits' => self::document(
                [self::line('1', '1000.00'), self::deduction('1000.00', '210.00', self::TAX_DOCUMENT)],
                deposits: self::deposits(),
            ),
            'overpaid-by-deposits' => self::document(
                [self::line('1', '1000.00'), self::deduction('1500.00', '0.00', self::ADVANCE, TaxTreatment::NotApplicable)],
                deposits: self::deposits(),
            ),
            'rounding-up' => self::document([self::line('1', '1260.00')], rounding: '0.40'),
            'rounding-down' => self::document([self::line('1', '1000.37')], rounding: '-0.45'),
            'discount' => self::discount(),
            'discount-of-a-price-with-vat' => self::document([self::line('2', '900.00', price: '1210.00', priceType: PriceType::WithVat, discount: '10')]),
            'whole-discount' => self::document([self::line('1', '1000.00'), self::line('1', '0.00', price: '500.00', discount: '100')]),
            'large-quantity' => self::largeQuantity(),
            'fraction-of-a-unit' => self::document([self::line('0.3333', '100.00', net: '33.33')]),
            'negative-price' => self::document([self::line('1', '1000.00'), self::line('1', '-100.00')]),
            'euro' => self::document([self::line('1', '1000.00')], currency: 'EUR'),
            'yen' => self::document([self::line('1', '1000', vat: '210')], currency: 'JPY'),
            'cash' => self::document([self::line('1', '1000.00')], method: PaymentMethod::Cash, iban: null),
            'card' => self::document([self::line('1', '1000.00')], method: PaymentMethod::Card, iban: null),
            'no-account' => self::document([self::line('1', '1000.00')], iban: null),
            'no-order-number' => self::document([self::line('1', '1000.00')], order: ''),
            'awkward-text' => self::document([self::line('1', '1000.00', text: "A&B <b>\u{159}</b>\u{1}\nsecond line"), self::line('1', '1.00', text: "\u{1}", unit: 'bottle')]),
            'bare-parties' => self::document(
                [self::line('1', '1000.00')],
                customer: new DocumentParty('Example Person', null, null, new Address('', '', '', 'DE'), '', null, '', '', null, null),
                issuer: new DocumentParty('Example Firm s.r.o.', null, 'CZ12345695', new Address('', '', '', 'CZ'), '', null, '', '', null, null),
            ),
        ];
    }

    public static function invoice(): IssuedDocument
    {
        return self::document(
            [self::line('2', '500.00', unit: 'h')],
            texts: ['Description', 'Before', 'After'],
        );
    }

    /**
     * @param list<DocumentLine>|null $lines
     */
    public static function creditNote(?array $lines = null, string $rounding = '0.00'): IssuedDocument
    {
        return self::document($lines ?? [self::line('-2', '500.00', unit: 'h')], kind: DocumentKind::CorrectionDocument, corrected: self::corrected(), rounding: $rounding);
    }

    /**
     * @param list<DocumentLine>|null $lines
     */
    public static function debitNote(?array $lines = null): IssuedDocument
    {
        return self::document($lines ?? [self::line('1', '400.00')], kind: DocumentKind::CorrectionDocument, corrected: self::corrected());
    }

    public static function reverseCharge(?DocumentParty $customer = null): IssuedDocument
    {
        return self::document([self::line('1', '1000.00', treatment: TaxTreatment::ReverseCharge)], customer: $customer ?? self::customer(vatId: 'DE123456789', registrationNumber: null));
    }

    public static function outsideVat(?DocumentParty $issuer = null): IssuedDocument
    {
        return self::document(
            [self::line('1', '1000.00', treatment: TaxTreatment::NotApplicable)],
            regime: VatRegime::NonPayer,
            issuer: $issuer ?? self::issuer(vatId: null),
        );
    }

    public static function taxedDeposit(): IssuedDocument
    {
        return self::document(
            [self::line('1', '1000.00'), self::line('1', '500.00', rate: '12'), self::deduction('400.00', '84.00', self::TAX_DOCUMENT), self::deduction('100.00', '12.00', self::TAX_DOCUMENT, rate: '12')],
            deposits: self::deposits(),
        );
    }

    public static function untaxedDeposit(): IssuedDocument
    {
        return self::document(
            [self::line('1', '1000.00'), self::deduction('500.00', '0.00', self::ADVANCE, TaxTreatment::NotApplicable), self::deduction('100.50', '0.00', self::ADVANCE, TaxTreatment::NotApplicable)],
            deposits: self::deposits(),
            rounding: '0.50',
        );
    }

    public static function discount(): IssuedDocument
    {
        return self::document([self::line('2', '900.00', price: '1000.00', discount: '10')]);
    }

    /** 1000 units at 10.00 with 21 % VAT: the rounded unit price times the quantity misses the amount by 4.46. */
    public static function largeQuantity(): IssuedDocument
    {
        return self::document([self::line('1000', '8.26', price: '10.00', priceType: PriceType::WithVat, net: '8264.46', vat: '1735.54')]);
    }

    public static function line(
        string $quantity,
        string $unitNet,
        string $unit = '',
        TaxTreatment $treatment = TaxTreatment::Standard,
        string $rate = '21',
        string $text = 'Work',
        ?string $price = null,
        PriceType $priceType = PriceType::WithoutVat,
        string $discount = '0',
        ?string $net = null,
        ?string $vat = null,
        ?string $deducts = null,
        string $currency = 'CZK',
    ): DocumentLine {
        $in = Currency::of($currency);
        $percent = $treatment->hasRate() ? Percent::fromString($rate) : null;
        $amount = null === $net ? Money::of($unitNet, $in)->multipliedBy($quantity) : Money::of($net, $in);

        return new PeppolLine(
            $text,
            Quantity::fromString($quantity),
            $unit,
            Money::of($price ?? $unitNet, $in),
            $priceType,
            $treatment,
            $percent,
            Percent::fromString($discount),
            Money::of($unitNet, $in),
            $amount,
            null === $vat ? $amount->multipliedBy($percent?->factorOf() ?? '0') : Money::of($vat, $in),
            $deducts,
        );
    }

    public static function issuer(?string $vatId = 'CZ12345695', ?string $registrationNumber = '12345695'): DocumentParty
    {
        return new DocumentParty('Example Firm s.r.o.', $registrationNumber, $vatId, new Address('Example Street 1', 'Example City', '100 00', 'CZ'), 'Example register, entry C 1', 'firm@example.com', '+420 000 000 001', '', null, null);
    }

    public static function customer(?string $vatId = 'CZ87654320', ?string $registrationNumber = '87654320'): DocumentParty
    {
        return new DocumentParty('Example Customer a.s.', $registrationNumber, $vatId, new Address('Customer Street 2', 'Customer City', '200 00', 'CZ'), 'Customer register, entry B 2', 'billing@example.com', '+420 000 000 000', '', null, null);
    }

    /**
     * @param list<DocumentLine>                                                        $lines
     * @param array<string, array{number: string, variableSymbol: string, taxed: bool}> $deposits
     * @param array{string, string, string}                                             $texts
     */
    public static function document(
        array $lines,
        DocumentKind $kind = DocumentKind::Invoice,
        ?DocumentParty $customer = null,
        ?DocumentParty $issuer = null,
        VatRegime $regime = VatRegime::Payer,
        string $currency = 'CZK',
        PaymentMethod $method = PaymentMethod::BankTransfer,
        ?string $iban = self::IBAN,
        string $order = 'PO-1',
        string $rounding = '0.00',
        array $deposits = [],
        ?CorrectedDocument $corrected = null,
        array $texts = ['', '', ''],
        ?string $customerId = self::CUSTOMER,
        string $variableSymbol = '20260007',
    ): IssuedDocument {
        $in = Currency::of($currency);
        $lines = array_map(static fn (DocumentLine $line): DocumentLine => $line->net()->currency() === $in ? $line : new PeppolLine(
            $line->text(), $line->quantity(), $line->unit(), self::in($line->price(), $in), $line->priceType(), $line->treatment(), $line->rate(), $line->discount(), self::in($line->unitNet(), $in), self::in($line->net(), $in), self::in($line->vat(), $in), $line->deducts(),
        ), $lines);
        $net = $vat = Money::ofMinor(0, $in);
        foreach ($lines as $line) {
            $net = $net->plus($line->net());
            $vat = $vat->plus($line->vat());
        }
        $round = Money::of($rounding, $in);

        return new IssuedDocument(
            '019a0000-0000-7000-8000-000000000001',
            $kind,
            DocumentKind::CorrectionDocument === $kind ? 'O720260001' : '20260007',
            $regime,
            TotalRounding::None,
            $in,
            '1',
            $customer ?? self::customer(),
            $issuer ?? self::issuer(),
            new \DateTimeImmutable('2026-11-01'),
            VatRegime::Payer === $regime ? new \DateTimeImmutable('2026-10-31') : null,
            new \DateTimeImmutable('2026-11-15'),
            $method,
            $iban,
            $variableSymbol,
            '',
            $order,
            $texts[0],
            $texts[1],
            $texts[2],
            DocumentLanguage::English,
            $lines,
            [],
            $net,
            $vat,
            $net->plus($vat),
            $round,
            $net->plus($vat)->plus($round),
            deductsAdvances: [] !== $deposits,
            deposits: $deposits,
            correctedNumber: $corrected?->number,
            correctionReason: $corrected instanceof CorrectedDocument ? 'Returned goods' : null,
            corrected: $corrected,
            customerId: $customerId,
        );
    }

    /** The same amount in major units of another currency. */
    private static function in(Money $money, Currency $currency): Money
    {
        return Money::ofMinor(intdiv($money->minor() * 10 ** $currency->minorUnits(), 10 ** $money->currency()->minorUnits()), $currency);
    }

    private static function deduction(string $net, string $vat, string $deducts, TaxTreatment $treatment = TaxTreatment::Standard, string $rate = '21'): DocumentLine
    {
        return self::line('1', '-'.$net, treatment: $treatment, rate: $rate, text: 'Deducted advance', vat: '-'.$vat, deducts: $deducts);
    }

    /**
     * @return array<string, array{number: string, variableSymbol: string, taxed: bool}>
     */
    private static function deposits(): array
    {
        return [
            self::TAX_DOCUMENT => ['number' => 'D820260001', 'variableSymbol' => '920260001', 'taxed' => true],
            self::ADVANCE => ['number' => 'Z920260001', 'variableSymbol' => '920260001', 'taxed' => false],
        ];
    }

    private static function corrected(): CorrectedDocument
    {
        return new CorrectedDocument('019a0000-0000-7000-8000-000000000009', DocumentKind::Invoice, '20260001', new \DateTimeImmutable('2026-10-01'));
    }
}
