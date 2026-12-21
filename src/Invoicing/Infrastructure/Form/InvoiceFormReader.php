<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Invoicing\Infrastructure\Form;

use Foresi\Invoicing\Contract\CorrectionInput;
use Foresi\Invoicing\Contract\CorrectionType;
use Foresi\Invoicing\Contract\DocumentKind;
use Foresi\Invoicing\Contract\DocumentLanguage;
use Foresi\Invoicing\Contract\DocumentParty;
use Foresi\Invoicing\Contract\InvoiceInput;
use Foresi\Invoicing\Contract\LineInput;
use Foresi\Invoicing\Contract\PaymentMethod;
use Foresi\Invoicing\Contract\Percent;
use Foresi\Invoicing\Contract\PriceType;
use Foresi\Invoicing\Contract\Quantity;
use Foresi\Invoicing\Contract\TaxOnReceiptChoice;
use Foresi\Invoicing\Contract\TaxTreatment;
use Foresi\Invoicing\Contract\VatRateKind;
use Foresi\Invoicing\Domain\Invoice;
use Foresi\Invoicing\Domain\VariableSymbol;
use Foresi\Party\Domain\Address;
use Foresi\Shared\Domain\Countries;
use Foresi\Shared\Domain\Currency;
use Foresi\Shared\Domain\Money;
use Foresi\Shared\Infrastructure\Http\TypedNumber;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Translation\LocaleSwitcher;
use Symfony\Component\Uid\Uuid;

/**
 * Reads the invoice form before anything is written: an expected mistake is a form
 * error, never an exception out of a write. Numbers come as TypedNumber reads them.
 * What is too long is refused, here or by IssueRules, and never
 * cut, and an amount is never rounded to fit.
 */
final readonly class InvoiceFormReader
{
    public const int MAX_TEXT = 2000;

    /** With nine fields a line this stays under the 1000 of PHP's max_input_vars; the sources of the lines are one field of their own. */
    public const int MAX_LINES = Invoice::MAX_LINES;

    /** A valid id of nothing: the rules answer it as unknown on either database. */
    public const string NO_ID = '00000000-0000-7000-8000-000000000000';

    /** The choices of the VAT cell; "none" is the only one of a form without VAT. */
    public const string VAT_BASE = 'base';
    public const string VAT_REDUCED = 'reduced';
    public const string VAT_SECOND_REDUCED = 'second_reduced';
    public const string VAT_REVERSE_CHARGE = 'reverse_charge';
    public const string VAT_EXEMPT = 'exempt';
    public const string VAT_NONE = 'none';

    private const string PRICE = '/^-?\d{1,13}(?:\.\d{1,2})?$/D';
    private const string QUANTITY = '/^-?\d{1,9}(?:\.\d{1,4})?$/D';
    private const string DISCOUNT = '/^\d{1,3}(?:\.\d{1,2})?$/D';
    private const string DATE = '/^20\d{2}-\d{2}-\d{2}$/D';
    private const array LINE_FIELDS = ['text', 'price', 'quantity', 'unit', 'priceType', 'vat', 'supplyCode', 'discount', 'deducts'];
    private const array CUSTOMER_FIELDS = ['name', 'registrationNumber', 'vatId', 'street', 'city', 'postalCode', 'countryCode', 'email', 'phone', 'web', 'registerEntry'];

    /**
     * The kind of a new document a person issues: an invoice or an advance invoice.
     * Anything else, a tax document on payment included, is an invoice.
     */
    public static function kind(string $value): DocumentKind
    {
        $kind = DocumentKind::tryFrom($value);

        return $kind instanceof DocumentKind && $kind->isIssuedByPerson() ? $kind : DocumentKind::Invoice;
    }

    public function read(Request $request, Currency $currency): InvoiceSubmission
    {
        $post = $request->request->all();
        $rows = $this->withoutEmptyRows($this->rows($post));
        $lines = $this->linesOf($rows, $currency);
        $customer = $this->customer($post);
        $values = $this->values($post, $rows, $customer);
        // Only the document takes it: on the form an empty description keeps following the first line.
        $description = '' === $values['description'] && [] !== $rows ? $rows[0]['text'] : $values['description'];

        $errors = $lines->errors;
        foreach (['textBefore' => $values['textBefore'], 'textAfter' => $values['textAfter'], 'description' => $description] as $field => $text) {
            if (mb_strlen($text) > self::MAX_TEXT) {
                $errors[$field] = 'invoice.problem.too_long';
            }
        }
        if ('1' === $values['customerEdit']) {
            $this->checkCopy($customer, $errors);
        }
        $issueDate = $this->date($values['issueDate'], 'issueDate', $errors);
        if ('' === $values['issueDate']) {
            $errors['issueDate'] = 'invoice.problem.issue_date_missing';
        }
        $kind = self::kind($values['kind']);
        $correction = DocumentKind::CorrectionDocument === $kind ? $this->correction($values, $errors) : null;
        // The tax point of a change is its decisive date (§42); that of an error is the original's, which the save sets.
        $taxPoint = CorrectionType::Change === $correction?->type ? $correction->decisiveDate : $this->date($values['taxPointDate'], 'taxPointDate', $errors);
        $dueDate = $this->date($values['dueDate'], 'dueDate', $errors);
        $method = PaymentMethod::tryFrom($values['paymentMethod']);
        if (!$method instanceof PaymentMethod) {
            $errors['paymentMethod'] = 'invoice.problem.payment_method_invalid';
        }
        $language = DocumentLanguage::tryFrom($values['language']);
        if (!$language instanceof DocumentLanguage) {
            $errors['language'] = 'invoice.problem.language_invalid';
        }

        $number = $values['number'];
        $peek = $values['numberPeek'];
        $input = new InvoiceInput(
            $this->seriesId($values['seriesId']),
            '' === $number || $number === $peek ? null : $number,
            $this->id($values['customerId']),
            '1' === $values['customerEdit'] ? $this->copy($customer) : null,
            $issueDate ?? new \DateTimeImmutable('today'),
            $taxPoint,
            $dueDate,
            $method ?? PaymentMethod::BankTransfer,
            '' === $values['bankAccount'] ? null : $values['bankAccount'],
            $values['variableSymbol'],
            $values['constantSymbol'],
            $values['orderNumber'],
            $description,
            $values['textBefore'],
            $values['textAfter'],
            $language ?? DocumentLanguage::Czech,
            $lines->lines,
            '' !== $peek && $values['variableSymbol'] === VariableSymbol::fromNumber($peek),
            $kind,
            TaxOnReceiptChoice::tryFrom($values['taxOnReceipt']),
            $correction,
            '' === $values['billedWork'] ? null : $values['billedWork'],
            '1' === $values['paidNote'],
            $currency,
            $this->typedRate($values, $kind),
        );
        $version = $this->text($post, 'version');

        return new InvoiceSubmission($values, $errors, $input, ctype_digit($version) ? (int) $version : 0);
    }

    /**
     * The rate the person typed; null for an empty field, for the published rate the
     * form showed, and for a corrective tax document, which has the rate of the
     * invoice it corrects.
     *
     * The save then looks the published one up for its rate day, which is the one
     * shown, or that of a new day when the person changed it since.
     *
     * @param array{exchangeRate: string, rateShown: string} $values
     */
    private function typedRate(array $values, DocumentKind $kind): ?string
    {
        $typed = $values['exchangeRate'];

        return '' === $typed || $typed === $values['rateShown'] || DocumentKind::CorrectionDocument === $kind ? null : $typed;
    }

    /**
     * @param array{correctedInvoiceId: string, correctionReason: string, correctionType: string, decisiveDate: string} $values
     * @param array<string, string>                                                                                     $errors
     */
    private function correction(array $values, array &$errors): CorrectionInput
    {
        $date = $this->date($values['decisiveDate'], 'decisiveDate', $errors);

        return new CorrectionInput($values['correctedInvoiceId'], $values['correctionReason'], CorrectionType::tryFrom($values['correctionType']), $date);
    }

    public function __construct(private LocaleSwitcher $locales)
    {
    }

    /**
     * PHP drops what lies past max_input_vars without a word, so the form ends with a
     * field of its own: without it, the end of the form did not arrive.
     */
    public function isComplete(Request $request): bool
    {
        return '1' === $request->request->getString('_complete');
    }

    /**
     * Every row counts here, so the answer goes row for row with the form.
     */
    public function lines(Request $request, Currency $currency): InvoiceLinesSubmission
    {
        $post = $request->request->all();

        return $this->linesOf($this->rows($post), $currency);
    }

    /**
     * @param array<string, string> $errors
     */
    public function date(string $value, string $field, array &$errors): ?\DateTimeImmutable
    {
        if ('' === $value) {
            return null;
        }
        $date = 1 === preg_match(self::DATE, $value) ? \DateTimeImmutable::createFromFormat('!Y-m-d', $value) : false;
        if (false === $date || $date->format('Y-m-d') !== $value) {
            $errors[$field] = 'invoice.problem.date_invalid';

            return null;
        }

        return $date;
    }

    /**
     * @param array<string, mixed>        $post
     * @param list<array<string, string>> $rows
     * @param array<string, string>       $customer
     *
     * @return array{kind: string, taxOnReceipt: string, seriesId: string, number: string, numberPeek: string, customerId: string, customerQuery: string, customerEdit: string, dueDateSet: string, issueDate: string, taxPointDate: string, dueDate: string, paymentMethod: string, bankAccount: string, variableSymbol: string, constantSymbol: string, orderNumber: string, description: string, textBefore: string, textAfter: string, language: string, paidNote: string, currency: string, exchangeRate: string, rateShown: string, correctedInvoiceId: string, correctionReason: string, correctionType: string, decisiveDate: string, billedWork: string, customer: array<string, string>, lines: list<array<string, string>>}
     */
    private function values(array $post, array $rows, array $customer): array
    {
        $field = fn (string $name): string => trim($this->text($post, $name));

        return [
            'kind' => $field('kind'), 'taxOnReceipt' => $field('taxOnReceipt'), 'seriesId' => $field('seriesId'), 'number' => $field('number'), 'numberPeek' => $field('numberPeek'),
            'customerId' => $field('customerId'), 'customerQuery' => $field('customerQuery'), 'customerEdit' => $field('customerEdit'), 'dueDateSet' => $field('dueDateSet'),
            'issueDate' => $field('issueDate'), 'taxPointDate' => $field('taxPointDate'), 'dueDate' => $field('dueDate'), 'paymentMethod' => $field('paymentMethod'), 'bankAccount' => $field('bankAccount'),
            'variableSymbol' => $field('variableSymbol'), 'constantSymbol' => $field('constantSymbol'), 'orderNumber' => $field('orderNumber'), 'description' => $field('description'),
            'textBefore' => $field('textBefore'), 'textAfter' => $field('textAfter'), 'language' => $field('language'), 'paidNote' => '1' === $field('paidNote') ? '1' : '',
            'currency' => strtoupper($field('currency')), 'exchangeRate' => $field('exchangeRate'), 'rateShown' => $field('rateShown'),
            'correctedInvoiceId' => $field('correctedInvoiceId'), 'correctionReason' => $field('correctionReason'), 'correctionType' => $field('correctionType'), 'decisiveDate' => $field('decisiveDate'),
            'billedWork' => $field('billedWork'),
            'customer' => $customer, 'lines' => $rows,
        ];
    }

    /**
     * @param array<string, mixed> $post
     *
     * @return list<array<string, string>>
     */
    private function rows(array $post): array
    {
        $lines = $post['lines'] ?? [];
        $rows = [];
        foreach (\is_array($lines) ? $lines : [] as $line) {
            if (\is_array($line)) {
                $row = [];
                foreach (self::LINE_FIELDS as $field) {
                    $value = $line[$field] ?? '';
                    $row[$field] = \is_string($value) ? trim($value) : '';
                }
                $rows[] = $row;
            }
        }
        foreach ($this->sources($post, \count($rows)) as $index => $source) {
            $rows[$index]['source'] = $source;
        }

        return $rows;
    }

    /**
     * Where each row came from, a line of time or a stored line, comes in one field
     * in the order of the rows, so it costs a line no field of max_input_vars.
     * Sources that do not go row for row are none: the rows are read without them.
     *
     * @param array<string, mixed> $post
     *
     * @return list<string>
     */
    private function sources(array $post, int $rows): array
    {
        $sent = $post['lineSources'] ?? '';
        $sources = \is_string($sent) ? json_decode($sent, true) : null;
        $none = array_fill(0, $rows, '');
        if (!\is_array($sources) || !array_is_list($sources) || \count($sources) !== $rows) {
            return $none;
        }
        $read = [];
        foreach ($sources as $source) {
            if (!\is_string($source)) {
                return $none;
            }
            $read[] = trim($source);
        }

        return $read;
    }

    /**
     * Rows nobody filled in are not lines; the first stays when all are empty, so
     * the form keeps a row and the rules can ask for it.
     *
     * @param list<array<string, string>> $rows
     *
     * @return list<array<string, string>>
     */
    private function withoutEmptyRows(array $rows): array
    {
        $filled = array_values(array_filter($rows, static fn (array $row): bool => '' !== $row['text'].$row['price'].$row['unit'].$row['discount']));

        return [] === $filled ? \array_slice($rows, 0, 1) : $filled;
    }

    /**
     * @param list<array<string, string>> $rows
     */
    private function linesOf(array $rows, Currency $currency): InvoiceLinesSubmission
    {
        $errors = [];
        $lines = [];
        foreach ($rows as $index => $row) {
            $field = 'lines.'.$index.'.';
            [$treatment, $kind] = $this->vat($row['vat']) ?? [TaxTreatment::Standard, VatRateKind::Base];
            if (null === $this->vat($row['vat'])) {
                $errors[$field.'vat'] = 'invoice.problem.vat_invalid';
            }
            $priceType = PriceType::tryFrom($row['priceType']);
            if (!$priceType instanceof PriceType) {
                $errors[$field.'priceType'] = 'invoice.problem.price_type_invalid';
            }
            $lines[] = new LineInput(
                $row['text'],
                $this->quantity($row['quantity'], $field, $errors),
                $row['unit'],
                $this->price($row['price'], $currency, $field, $errors),
                $priceType ?? PriceType::WithoutVat,
                $treatment,
                $kind,
                '' === $row['supplyCode'] ? null : $row['supplyCode'],
                $this->discount($row['discount'], $field, $errors),
                Uuid::isValid($row['deducts']) ? $row['deducts'] : null,
                '' === $row['source'] ? null : $row['source'],
            );
        }

        return new InvoiceLinesSubmission($lines, $rows, $errors);
    }

    /**
     * @return array{TaxTreatment, ?VatRateKind}|null
     */
    private function vat(string $choice): ?array
    {
        return match ($choice) {
            self::VAT_BASE => [TaxTreatment::Standard, VatRateKind::Base],
            self::VAT_REDUCED => [TaxTreatment::Standard, VatRateKind::Reduced],
            self::VAT_SECOND_REDUCED => [TaxTreatment::Standard, VatRateKind::SecondReduced],
            self::VAT_REVERSE_CHARGE => [TaxTreatment::ReverseCharge, null],
            self::VAT_EXEMPT => [TaxTreatment::Exempt, null],
            self::VAT_NONE => [TaxTreatment::NotApplicable, null],
            default => null,
        };
    }

    /**
     * @param array<string, string> $errors
     */
    private function price(string $typed, Currency $currency, string $field, array &$errors): Money
    {
        $decimal = $this->decimal($typed);
        if ('' === $decimal) {
            return Money::ofMinor(0, $currency);
        }
        if (1 !== preg_match(self::PRICE, $decimal)) {
            $errors[$field.'price'] = 'invoice.problem.price_invalid';

            return Money::ofMinor(0, $currency);
        }

        return Money::of($decimal, $currency);
    }

    /**
     * @param array<string, string> $errors
     */
    private function quantity(string $typed, string $field, array &$errors): Quantity
    {
        $decimal = $this->decimal($typed);
        if ('' === $decimal) {
            return Quantity::fromString('1');
        }
        if (1 !== preg_match(self::QUANTITY, $decimal)) {
            $errors[$field.'quantity'] = 'invoice.problem.quantity_invalid';

            return Quantity::fromString('1');
        }

        return Quantity::fromString($decimal);
    }

    /**
     * @param array<string, string> $errors
     */
    private function discount(string $typed, string $field, array &$errors): Percent
    {
        $decimal = $this->decimal($typed);
        if ('' === $decimal) {
            return Percent::fromString('0');
        }
        try {
            if (1 === preg_match(self::DISCOUNT, $decimal)) {
                return Percent::fromString($decimal);
            }
        } catch (\InvalidArgumentException) {
            // Over 100: the same mistake as a word.
        }
        $errors[$field.'discount'] = 'invoice.problem.discount_invalid';

        return Percent::fromString('0');
    }

    private function decimal(string $typed): string
    {
        return TypedNumber::decimal($typed, $this->locales->getLocale());
    }

    /**
     * @param array<string, string> $customer
     * @param array<string, string> $errors
     */
    private function checkCopy(array $customer, array &$errors): void
    {
        if ('' !== $customer['countryCode'] && !Countries::supports($customer['countryCode'])) {
            $errors['customer.countryCode'] = 'invoice.problem.country_invalid';
        }
        if ('' !== $customer['email'] && false === filter_var($customer['email'], \FILTER_VALIDATE_EMAIL)) {
            $errors['customer.email'] = 'invoice.problem.email_invalid';
        }
    }

    private function seriesId(string $id): ?string
    {
        return '' === $id ? null : $this->id($id);
    }

    private function id(string $id): string
    {
        return Uuid::isValid($id) ? $id : self::NO_ID;
    }

    /**
     * @param array<string, mixed> $post
     *
     * @return array<string, string>
     */
    private function customer(array $post): array
    {
        $sent = $post['customer'] ?? [];
        $customer = [];
        foreach (self::CUSTOMER_FIELDS as $field) {
            $value = \is_array($sent) ? ($sent[$field] ?? '') : '';
            $customer[$field] = \is_string($value) ? trim($value) : '';
        }

        return $customer;
    }

    /**
     * @param array<string, string> $customer
     */
    private function copy(array $customer): DocumentParty
    {
        return new DocumentParty(
            $customer['name'],
            '' === $customer['registrationNumber'] ? null : $customer['registrationNumber'],
            '' === $customer['vatId'] ? null : $customer['vatId'],
            new Address($customer['street'], $customer['city'], $customer['postalCode'], $customer['countryCode']),
            $customer['registerEntry'],
            '' === $customer['email'] ? null : $customer['email'],
            $customer['phone'],
            $customer['web'],
            null,
            null,
        );
    }

    /**
     * @param array<string, mixed> $post
     */
    private function text(array $post, string $field): string
    {
        $value = $post[$field] ?? '';

        return \is_string($value) ? $value : '';
    }
}
