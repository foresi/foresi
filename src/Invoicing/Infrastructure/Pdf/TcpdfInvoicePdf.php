<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Invoicing\Infrastructure\Pdf;

use Foresi\Invoicing\Application\DocumentOutputs;
use Foresi\Invoicing\Application\InvoicePdf;
use Foresi\Invoicing\Application\RenderedPdf;
use Foresi\Invoicing\Application\UndrawableDocument;
use Foresi\Invoicing\Contract\DocumentFormat;
use Foresi\Invoicing\Contract\DocumentKind;
use Foresi\Invoicing\Contract\DocumentLine;
use Foresi\Invoicing\Contract\DocumentParty;
use Foresi\Invoicing\Contract\ElectronicFile;
use Foresi\Invoicing\Contract\InvoicingCountries;
use Foresi\Invoicing\Contract\InvoicingCountry;
use Foresi\Invoicing\Contract\IssuedDocument;
use Foresi\Invoicing\Contract\NumberKey;
use Foresi\Invoicing\Contract\Output\PaymentCode;
use Foresi\Invoicing\Contract\Percent;
use Foresi\Invoicing\Contract\PriceType;
use Foresi\Invoicing\Contract\RateSummary;
use Foresi\Invoicing\Contract\TaxTreatment;
use Foresi\Invoicing\Contract\VatRegime;
use Foresi\Invoicing\Infrastructure\Form\AmountText;
use Foresi\Party\Application\FirmImages;
use Foresi\Shared\Domain\Countries;
use Foresi\Shared\Domain\Currency;
use Foresi\Shared\Domain\Decimals;
use Foresi\Shared\Domain\Money;
use Foresi\Shared\Infrastructure\Pdf\EmbeddedFile;
use Foresi\Shared\Infrastructure\Pdf\PdfEngine;
use Foresi\Shared\Infrastructure\Pdf\QrFigure;
use Symfony\Component\Translation\LocaleSwitcher;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

/**
 * The invoice PDF. The template is autoescaped, so text of a document can never
 * become markup, and everything it prints comes from the document given.
 *
 * The unit price the table prints is the one before the discount, and the base the
 * one after it. A stored unit net is already after the discount: printed beside the
 * discount column it would read as discounted twice. So a discounted line shows the
 * stored price, without VAT by the rule the line was priced with, and a line without
 * a discount shows the stored unit net.
 *
 * A document in another currency than the firm's keeps its lines and totals in its
 * own currency. Its recap adds the VAT of each rate in the firm's currency, as the
 * document fixed it when it was saved, and a line under it states the rate.
 */
final readonly class TcpdfInvoicePdf implements InvoicePdf
{
    public const float QR_SIZE_MM = 32.0;
    private const string TEMPLATE = '@Invoicing/pdf/invoice.html.twig';
    /** Inside the white plate of the panel, on a page whose body starts at the top margin. */
    private const float QR_X = 125.6;
    private const float QR_Y = 78.0;
    private const array LOGO_BOX = [52.0, 16.0];
    private const array STAMP_BOX = [48.0, 24.0];
    /** The least a column takes, in millimetres; the text column has what the others leave. */
    private const array PAYER_COLUMNS = ['quantity' => 12.6, 'unit' => 9.0, 'price' => 19.8, 'discount' => 10.8, 'rate' => 10.8, 'base' => 19.8, 'vat' => 18.0, 'total' => 19.8];
    private const array PLAIN_COLUMNS = ['quantity' => 16.2, 'unit' => 10.8, 'price' => 25.2, 'discount' => 12.6, 'total' => 25.2];
    private const array RECAP_COLUMNS = ['base' => 21.9, 'vat' => 21.9, 'total' => 23.0];
    /** A fourth column, for the VAT in the firm's currency, in the same width. */
    private const array FOREIGN_RECAP_COLUMNS = ['base' => 18.0, 'vat' => 18.0, 'home' => 18.0, 'total' => 19.0];
    /** A rate prints at least this many decimals, and every one it has beyond them. */
    private const int RATE_DECIMALS = 3;
    /** The items table shrinks its type before a value would break. */
    private const array TABLE_SIZES = [8.0, 7.5, 7.0, 6.5, 6.0];
    private const float SMALLEST_TABLE_SIZE = 6.0;
    private const float LAST_RESORT_SHARE = 0.6;
    private const float TABLE_WIDTH_MM = 180.0;
    private const float RECAP_WIDTH_MM = 115.2;
    private const float CELL_PADDING_MM = 3.0;
    private const float LEAST_TEXT_MM = 40.0;
    private const float LEAST_LABEL_MM = 36.0;
    /** The document and order numbers shrink to one line. */
    private const array NUMBER_SIZES = [20.0, 17.0, 14.0, 12.0, 10.0, 8.5, 7.5, 6.5];
    private const array ORDER_SIZES = [8.5, 7.5, 6.5, 5.5];
    private const float NUMBER_WIDTH_QR_MM = 96.0;
    private const float NUMBER_WIDTH_MM = 88.0;
    private const float ORDER_WIDTH_MM = 58.0;

    public function __construct(
        private Environment $twig,
        private PdfEngine $engine,
        private InvoicingCountries $countries,
        private FirmImages $images,
        private LocaleSwitcher $locales,
        private TranslatorInterface $translator,
        private AmountText $amounts,
        private PdfFont $font,
        private DocumentFormat $format,
        private DocumentOutputs $outputs,
    ) {
    }

    public function render(IssuedDocument $document): RenderedPdf
    {
        $country = $this->countries->for($document->issuer->address->countryCode);
        // A document in the trash is no longer one to pay or to import, and a credit note asks for no payment.
        $files = $this->outputs->embeddedFiles($document);
        // The first payment code takes the one place the layout has for it.
        $code = $this->outputs->paymentCodes($document)[0] ?? null;

        return $this->locales->runWithLocale($document->language->value, function () use ($document, $country, $files, $code): RenderedPdf {
            $view = $this->view($document, $country, $code);
            $template = $this->twig->load(self::TEMPLATE);

            $bytes = $this->engine->document(
                $this->trans('invoice.pdf.document_title', ['number' => $document->number, 'kind' => $document->kind->value]),
                $document->language->value,
                $template->renderBlock('body', ['doc' => $view]),
                array_map(static fn (ElectronicFile $file): EmbeddedFile => new EmbeddedFile($file->name, $file->content, $file->mime), $files),
                $code instanceof PaymentCode ? new QrFigure($code->payload, $this->trans('invoice.pdf.qr_alt', ['code' => $code->caption, 'number' => $document->number]), self::QR_X, self::QR_Y, self::QR_SIZE_MM, $code->errorCorrection->value) : null,
                trim($template->renderBlock('head', ['doc' => $view])),
                fn (int $page, int $pages): string => $this->trans('invoice.pdf.footer', ['title' => $this->trans('invoice.pdf.document_title', ['number' => $document->number, 'kind' => $document->kind->value]), 'page' => (string) $page, 'pages' => (string) $pages]),
            );

            // Named after the first file it carries, as a Czech firm's "-isdoc.pdf".
            return new RenderedPdf($bytes, NumberKey::of($document->number).(isset($files[0]) ? '-'.str_replace('_', '-', $files[0]->format).'.pdf' : '.pdf'));
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function view(IssuedDocument $document, InvoicingCountry $country, ?PaymentCode $code): array
    {
        $hasQr = $code instanceof PaymentCode;
        $payer = VatRegime::Payer === $document->regime;
        $correction = DocumentKind::CorrectionDocument === $document->kind;
        $credit = $document->isCreditNote();
        // A credit note asks for nothing: what it shows is what goes back.
        $asked = $credit ? Money::ofMinor(-$document->toPay()->minor(), $document->currency) : $document->toPay();
        $hasDiscount = array_any($document->lines, static fn (DocumentLine $line): bool => 0 < $line->discount()->basisPoints());

        $lines = array_map($this->line(...), $document->lines);
        $rounding = $document->rounding->isZero() ? null : [
            'quantity' => $this->amounts->quantity('1.0000'),
            'amount' => $this->amount($document->rounding),
            'zero' => $this->amount(Money::ofMinor(0, $document->currency)),
        ];
        $home = null === $document->homeSummaries ? null : $country->homeCurrency();
        $recap = array_map(fn (RateSummary $summary): array => $this->recapRow($summary, $document), $document->summaries);
        $totals = ['base' => $this->amount($document->net), 'vat' => $this->hasCharge($document) ? $this->amount($document->vat) : '', 'total' => $this->amount($document->gross)];
        $recapHeads = ['base' => $this->trans('invoice.pdf.base'), 'vat' => $this->trans('invoice.pdf.vat'), 'total' => $this->trans('invoice.pdf.total')];
        if ($home instanceof Currency) {
            $totals['home'] = $this->hasCharge($document) ? $this->amount($this->homeVat($document, $home)) : '';
            $recapHeads['home'] = $this->trans('invoice.pdf.vat_home', ['currency' => $home->code()]);
        }
        [$columns, $size] = $this->columns($payer, $hasDiscount, $lines, $rounding);
        [$recapColumns, $recapSize] = $payer ? $this->fitted($home instanceof Currency ? self::FOREIGN_RECAP_COLUMNS : self::RECAP_COLUMNS, [...$recap, $totals], 'label', self::RECAP_WIDTH_MM, self::LEAST_LABEL_MM, $size, $recapHeads) : [[], $size];

        return [
            'trashed' => $document->trashed,
            'columns' => $columns,
            'tableSize' => $size,
            'recapSize' => $recapSize,
            'numberSize' => $this->stepped($document->number, $hasQr ? self::NUMBER_WIDTH_QR_MM : self::NUMBER_WIDTH_MM, self::NUMBER_SIZES),
            'orderSize' => $this->stepped($document->orderNumber, self::ORDER_WIDTH_MM, self::ORDER_SIZES),
            'recapColumns' => $recapColumns,
            'payer' => $payer,
            'title' => $this->trans(TranslatedDocumentTitles::keyOf($document)),
            'subtitle' => $correction ? $this->trans($credit ? 'invoice.pdf.credit_note' : 'invoice.pdf.debit_note') : null,
            'correction' => $correction ? $this->correction($document) : null,
            'creditNote' => $credit,
            // Martin's iDoklad advances carry the recap with this line: they are no tax document.
            'recapNote' => DocumentKind::Advance === $document->kind && $payer ? $this->trans('invoice.pdf.advance_recap_note') : null,
            'homeVatHead' => $recapHeads['home'] ?? null,
            'homeVat' => $totals['home'] ?? null,
            'exchangeRate' => $home instanceof Currency ? $this->exchangeRate($document, $home) : null,
            'number' => $document->number,
            'issuer' => $this->party($document->issuer, $payer),
            'customer' => $this->party($document->customer, $payer),
            'issueDate' => $this->format->date($document->issueDate, $document->language),
            'taxPointDate' => $document->taxPointDate instanceof \DateTimeImmutable ? $this->format->date($document->taxPointDate, $document->language) : null,
            'taxPointLabel' => $this->trans(match (true) {
                DocumentKind::PaymentTaxDocument === $document->kind => 'invoice.pdf.tax_point_payment',
                $payer => 'invoice.pdf.tax_point',
                default => 'invoice.pdf.supply_date',
            }),
            'advanceNumber' => $document->advanceNumber,
            // Paid by the payment it taxes, as iDoklad says on it.
            'payableLabel' => $this->trans(match (true) {
                $credit => 'invoice.pdf.to_return',
                ($document->kind->isPayable() && !$document->paidNote) || $correction => 'invoice.pdf.payable',
                default => 'invoice.pdf.total_paid',
            }),
            'dueDate' => $this->format->date($document->dueDate, $document->language),
            // A document that says it is paid shows no account to pay to.
            'account' => $document->paidNote ? null : $country->domesticAccount($document->bankAccount ?? ''),
            'iban' => $document->paidNote ? null : $document->bankAccount,
            'paymentMethod' => $this->trans('invoice.payment.'.$document->paymentMethod->value),
            'variableSymbol' => $document->variableSymbol,
            'constantSymbol' => $document->constantSymbol,
            'orderNumber' => $document->orderNumber,
            'description' => $document->description,
            'textBefore' => $document->textBefore,
            'textAfter' => $document->textAfter,
            'hasQr' => $hasQr,
            'qrLabel' => $code?->caption,
            'hasDiscount' => $hasDiscount,
            'lines' => $lines,
            'rounding' => $rounding,
            'notes' => $this->notes($document, $country),
            'recap' => $recap,
            'net' => $totals['base'],
            'vat' => $totals['vat'],
            'gross' => $totals['total'],
            'payable' => $this->format->money($credit ? $asked : $document->payable, $document->language),
            // The payment box asks for what is left once part is paid, under its own label; the totals keep the whole payable.
            'toPay' => $this->format->money($asked, $document->language),
            'toPayLabel' => $this->trans(match (true) {
                $credit => 'invoice.pdf.to_return',
                $correction => 'invoice.pdf.payable',
                !$document->kind->isPayable(), $document->paidNote => 'invoice.pdf.do_not_pay',
                $document->deductsAdvances && $document->payable->isNegative() => 'invoice.pdf.to_refund',
                $document->deductsAdvances && $document->payable->isZero() => 'invoice.pdf.settled_by_advances',
                $document->leftToPay instanceof Money => 'invoice.pdf.left_to_pay',
                default => 'invoice.pdf.payable',
            }),
            'logo' => $this->image($document->issuer->logo, self::LOGO_BOX, $document->issuer->name),
            'stamp' => $this->image($document->issuer->stamp, self::STAMP_BOX, $this->trans('invoice.pdf.stamp_alt', ['name' => $document->issuer->name])),
        ];
    }

    /**
     * The particulars a corrective tax document states: what it corrects, why, the
     * day of the fact, and its differences from its own totals.
     *
     * @return array{corrects: string|null, reason: string|null, decisiveDate: string|null, base: string, vat: string, total: string}
     */
    private function correction(IssuedDocument $document): array
    {
        return [
            'corrects' => null === $document->correctedNumber ? null : $this->trans('invoice.pdf.corrects', ['number' => $document->correctedNumber]),
            'reason' => null === $document->correctionReason ? null : $this->trans('invoice.pdf.correction_reason', ['reason' => $document->correctionReason]),
            'decisiveDate' => $document->decisiveDate instanceof \DateTimeImmutable ? $this->trans('invoice.pdf.decisive_date', ['date' => $this->format->date($document->decisiveDate, $document->language)]) : null,
            'base' => $this->format->money($document->net, $document->language),
            'vat' => $this->format->money($document->vat, $document->language),
            'total' => $this->format->money($document->gross, $document->language),
        ];
    }

    /**
     * @return array<string, string|null>
     */
    private function party(DocumentParty $party, bool $payer): array
    {
        return [
            'name' => $party->name,
            'street' => $party->address->street,
            'postalCode' => $party->address->postalCode,
            'city' => $party->address->city,
            'country' => Countries::name($party->address->countryCode, $this->locales->getLocale()),
            'registrationNumber' => $party->registrationNumber,
            // A non-payer document names no VAT number, the customer's included.
            'vatId' => $payer ? $party->vatId : null,
            'registerEntry' => $party->registerEntry,
            'email' => $party->email,
            'phone' => $party->phone,
            'web' => $party->web,
        ];
    }

    /**
     * The widths of the items table and the size of its type, from what the cells hold.
     *
     * @param list<array<string, string>> $lines
     * @param array<string, string>|null  $rounding
     *
     * @return array{array<string, string>, float}
     */
    private function columns(bool $payer, bool $hasDiscount, array $lines, ?array $rounding): array
    {
        $least = $payer ? self::PAYER_COLUMNS : self::PLAIN_COLUMNS;
        if (!$hasDiscount) {
            unset($least['discount']);
        }
        $rows = null === $rounding ? $lines : [...$lines, ['quantity' => $rounding['quantity'], 'price' => $rounding['amount'], 'base' => $rounding['amount'], 'vat' => $rounding['zero'], 'total' => $rounding['amount']]];

        return $this->fitted($least, $rows, 'text', self::TABLE_WIDTH_MM, self::LEAST_TEXT_MM, null, $this->heads($payer, $least));
    }

    /**
     * The header of each sized column of the items table, as the template prints it.
     *
     * @param array<string, float> $least
     *
     * @return array<string, string>
     */
    private function heads(bool $payer, array $least): array
    {
        $keys = [
            'quantity' => 'invoice.pdf.quantity',
            'unit' => 'invoice.pdf.unit',
            'price' => $payer ? 'invoice.pdf.unit_price' : 'invoice.pdf.unit_price_plain',
            'discount' => 'invoice.pdf.discount',
            'rate' => 'invoice.pdf.rate',
            'base' => 'invoice.pdf.base',
            'vat' => 'invoice.pdf.vat',
            'total' => 'invoice.pdf.total',
        ];

        return array_map($this->trans(...), array_intersect_key($keys, $least));
    }

    /**
     * Gives every column room for its longest value and its whole header, and the
     * free column the rest, at the largest type that leaves the free column usable.
     * A value or a header then has no reason to break: only the free column wraps,
     * and a unit at its spaces. Sizes start at the given one.
     *
     * @param array<string, float>        $least
     * @param list<array<string, string>> $rows
     * @param array<string, string>       $heads the header of a column, kept on one line
     *
     * @return array{array<string, string>, float}
     *
     * @throws UndrawableDocument when no size leaves the free column usable
     */
    private function fitted(array $least, array $rows, string $free, float $width, float $leastFree, ?float $size = null, array $heads = []): array
    {
        foreach (self::TABLE_SIZES as $candidate) {
            if (null !== $size && $candidate > $size) {
                continue;
            }
            $widths = $least;
            foreach (array_keys($least) as $column) {
                foreach ($rows as $row) {
                    $widths[$column] = max($widths[$column], $this->font->longestWord($row[$column] ?? '', $candidate) + self::CELL_PADDING_MM);
                }
                $widths[$column] = max($widths[$column], $this->font->width($heads[$column] ?? '', $candidate) + self::CELL_PADDING_MM);
            }
            // The smallest type may narrow the free column further: it is the last step before refusing.
            if ($width - array_sum($widths) >= $leastFree * (self::SMALLEST_TABLE_SIZE === $candidate ? self::LAST_RESORT_SHARE : 1.0)) {
                $columns = array_map(static fn (float $mm): string => \sprintf('%.2F%%', 100 * $mm / $width), $widths);
                $columns[$free] = \sprintf('%.2F%%', 100 * ($width - array_sum($widths)) / $width);

                return [$columns, $candidate];
            }
        }

        throw new UndrawableDocument('The values of the document do not fit its table.');
    }

    /**
     * The largest size that keeps a text on one line, or the smallest there is.
     *
     * @param non-empty-list<float> $sizes from the largest
     */
    private function stepped(string $text, float $width, array $sizes): float
    {
        foreach ($sizes as $size) {
            if ($this->font->width($text, $size) <= $width) {
                return $size;
            }
        }

        return $sizes[array_key_last($sizes)];
    }

    /**
     * @return array<string, string>
     */
    private function line(DocumentLine $line): array
    {
        $rate = $line->treatment()->hasRate() ? $line->rate() : null;
        $discounted = 0 < $line->discount()->basisPoints();

        return [
            'text' => $line->text(),
            'quantity' => $this->amounts->quantity($line->quantity()->toDecimal()),
            'unit' => $line->unit(),
            'price' => $this->amount($this->unitPrice($line)),
            'discount' => $discounted ? $this->percent($line->discount()) : '',
            'rate' => $rate instanceof Percent ? $this->amounts->trimmed($rate->decimal()) : '',
            'base' => $this->amount($line->net()),
            'vat' => $rate instanceof Percent ? $this->amount($line->vat()) : '',
            'total' => $this->amount($line->gross()),
        ];
    }

    /**
     * The price without VAT and before the discount; see the class comment.
     */
    private function unitPrice(DocumentLine $line): Money
    {
        if (0 === $line->discount()->basisPoints()) {
            return $line->unitNet();
        }
        $rate = $line->rate();

        return PriceType::WithVat === $line->priceType() && $rate instanceof Percent
            ? $line->price()->dividedBy($rate->inclusiveFactor())
            : $line->price();
    }

    /**
     * Each statutory note once, with every code the lines name.
     *
     * @return list<string>
     */
    private function notes(IssuedDocument $document, InvoicingCountry $country): array
    {
        $notes = [];
        foreach ([TaxTreatment::ReverseCharge, TaxTreatment::Exempt] as $treatment) {
            $lines = array_filter($document->lines, static fn (DocumentLine $line): bool => $treatment === $line->treatment());
            $key = [] === $lines ? null : $country->noteKey($treatment);
            if (null === $key) {
                continue;
            }
            $codes = array_unique(array_filter(array_map(static fn (DocumentLine $line): string => (string) $line->supplyCode(), $lines), static fn (string $code): bool => '' !== $code));
            $notes[] = $this->trans($key, ['code' => [] === $codes ? 'none' : implode(', ', $codes)]);
        }

        return $notes;
    }

    /**
     * A row is named by its rate, or by the treatment where there is no rate to name.
     * A document in another currency adds the VAT of the row in the firm's currency.
     *
     * @return array<string, string>
     */
    private function recapRow(RateSummary $summary, IssuedDocument $document): array
    {
        $charged = $summary->rate instanceof Percent;
        $row = [
            'label' => $charged
                ? $this->trans('invoice.rate', ['rate' => $this->amounts->trimmed($summary->rate->decimal())])
                : $this->trans('invoice.pdf.recap.'.$summary->treatment->value),
            'base' => $this->amount($summary->base),
            'vat' => $charged ? $this->amount($summary->vat) : '',
            'total' => $this->amount($summary->gross),
        ];
        if (null !== $document->homeSummaries) {
            $home = array_find($document->homeSummaries, static fn (RateSummary $fixed): bool => $fixed->treatment === $summary->treatment && $fixed->rate?->basisPoints() === $summary->rate?->basisPoints());
            $row['home'] = $charged && $home instanceof RateSummary ? $this->amount($home->vat) : '';
        }

        return $row;
    }

    /**
     * The VAT of the document in the firm's currency: its fixed summaries added up.
     */
    private function homeVat(IssuedDocument $document, Currency $home): Money
    {
        $vat = Money::ofMinor(0, $home);
        foreach ($document->homeSummaries ?? [] as $summary) {
            $vat = $vat->plus($summary->vat);
        }

        return $vat;
    }

    /**
     * "Kurz: 1 EUR = 25,140 CZK, vyhlášený 21. 12. 2026"; a typed rate names no day.
     * The source of the rate is not stored, so the line names none.
     */
    private function exchangeRate(IssuedDocument $document, Currency $home): string
    {
        $published = $document->exchangeRateDate;

        return $this->trans('invoice.pdf.exchange_rate', [
            'currency' => $document->currency->code(),
            'rate' => $this->rate($document->exchangeRate),
            'home' => $home->code(),
            'date' => $published instanceof \DateTimeImmutable ? $this->format->date($published, $document->language) : 'none',
        ]);
    }

    /**
     * "25.14" gives "25,140" in Czech and "25.140" in English; "25.1234" keeps its four places.
     */
    private function rate(string $rate): string
    {
        $decimal = Decimals::withPlaces($rate, self::RATE_DECIMALS);
        $separator = new \NumberFormatter($this->locales->getLocale(), \NumberFormatter::DECIMAL)->getSymbol(\NumberFormatter::DECIMAL_SEPARATOR_SYMBOL);

        return str_replace('.', $separator, $decimal);
    }

    private function hasCharge(IssuedDocument $document): bool
    {
        return array_any($document->summaries, static fn (RateSummary $summary): bool => $summary->rate instanceof Percent);
    }

    /**
     * A file gone from the store costs the picture, never the document.
     *
     * @param array{float, float} $box the most it may take, in millimetres
     *
     * @return array{path: string, alt: string, width: string, height: string}|null
     */
    private function image(?string $name, array $box, string $alt): ?array
    {
        if (null === $name) {
            return null;
        }
        try {
            $path = $this->images->path($name);
        } catch (\RuntimeException|\InvalidArgumentException) {
            return null;
        }
        $size = getimagesize($path);
        if (false === $size || 0 === $size[0] || 0 === $size[1]) {
            return null;
        }
        $scale = min($box[0] / $size[0], $box[1] / $size[1]);

        return [
            'path' => $path,
            'alt' => $alt,
            'width' => \sprintf('%.2Fmm', $size[0] * $scale),
            'height' => \sprintf('%.2Fmm', $size[1] * $scale),
        ];
    }

    private function amount(Money $money): string
    {
        return $this->amounts->grouped($money);
    }

    private function percent(Percent $percent): string
    {
        return $this->amounts->trimmed($percent->decimal())."\u{a0}%";
    }

    /**
     * @param array<string, string> $parameters
     */
    private function trans(string $key, array $parameters = []): string
    {
        return $this->translator->trans($key, $parameters);
    }
}
