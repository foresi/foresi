<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Invoicing\Integration\Country;

use Foresi\Invoicing\Application\DocumentRates;
use Foresi\Invoicing\Application\EditInvoice;
use Foresi\Invoicing\Application\IssueInvoice;
use Foresi\Invoicing\Contract\InvoiceInput;
use Foresi\Invoicing\Contract\LineInput;
use Foresi\Invoicing\Contract\Percent;
use Foresi\Invoicing\Contract\PriceType;
use Foresi\Invoicing\Contract\Quantity;
use Foresi\Invoicing\Contract\RateSummary;
use Foresi\Invoicing\Contract\TaxTreatment;
use Foresi\Invoicing\Contract\VatRateKind;
use Foresi\Shared\Domain\Currency;
use Foresi\Shared\Domain\Money;
use Foresi\Tests\Invoicing\Application\InvoiceTestCase;
use Foresi\Tests\ReceivedDocuments\Support\FixedExchangeRates;

/**
 * The rate an issue and an edit give a document in another currency: published
 * for its rate day, or typed and kept; looked up again only for a new rate day.
 */
final class DocumentRatesTest extends InvoiceTestCase
{
    private FixedExchangeRates $published;
    private IssueInvoice $issuing;
    private EditInvoice $editing;

    protected function setUp(): void
    {
        parent::setUp();
        $this->published = new FixedExchangeRates();
        $this->published->set('EUR', '24.300', publishedOn: '2026-10-30');
        $rates = new DocumentRates($this->published);
        $this->issuing = $this->built(IssueInvoice::class, ['rates' => $rates]);
        $this->editing = $this->built(EditInvoice::class, ['rates' => $rates]);
    }

    public function testAnEditKeepsThePublishedRateWhileTheTaxPointStaysAndTakesTheNewDaysOtherwise(): void
    {
        $invoice = $this->issuing->issue($this->euro());
        $this->published->set('EUR', '25.000', publishedOn: '2026-11-19');

        $kept = $this->editing->edit($invoice->id(), $this->euro(['description' => 'Changed']), $invoice->version());
        self::assertSame('24.3', $kept->exchangeRate());
        self::assertSame('2026-10-30', $kept->exchangeRateDate()?->format('Y-m-d'));

        $moved = $this->editing->edit($invoice->id(), $this->euro(['issueDate' => new \DateTimeImmutable('2026-11-20'), 'taxPointDate' => new \DateTimeImmutable('2026-11-20')]), $kept->version());
        self::assertSame('25', $moved->exchangeRate());
        self::assertSame('2026-11-19', $moved->exchangeRateDate()?->format('Y-m-d'));
        self::assertSame(52_500, array_sum(array_map(static fn (RateSummary $summary): int => $summary->vat->minor(), $moved->homeSummaries() ?? [])), '21.00 EUR at 25 on the new day.');
    }

    public function testAnEditKeepsATypedRateOnAnyDay(): void
    {
        $invoice = $this->issuing->issue($this->euro(['exchangeRate' => '25.1']));
        self::assertNull($invoice->exchangeRateDate());

        $moved = $this->editing->edit($invoice->id(), $this->euro(['issueDate' => new \DateTimeImmutable('2026-11-20'), 'taxPointDate' => new \DateTimeImmutable('2026-11-20')]), $invoice->version());

        self::assertSame('25.1', $moved->exchangeRate());
        self::assertNull($moved->exchangeRateDate());
        self::assertSame([], $this->published->asked, 'A typed rate is never looked up.');
    }

    public function testADocumentInTheHomeCurrencyHasTheRateOneAndNoCrowns(): void
    {
        $invoice = $this->issuing->issue($this->input());

        self::assertSame('1', $invoice->exchangeRate());
        self::assertNull($invoice->exchangeRateDate());
        self::assertNull($invoice->homeSummaries());
        self::assertSame([], $this->published->asked);
    }

    public function testRefusalsNameTheRateField(): void
    {
        $rates = new DocumentRates($this->published);
        $refused = $this->refusalOf(fn (): \Foresi\Invoicing\Application\DocumentRate => $rates->of($this->euro(['exchangeRate' => 'x']), Currency::of('EUR'), Currency::of('CZK'), null, null, new \DateTimeImmutable('2026-11-01')));
        self::assertSame(['invoice.problem.exchange_rate_invalid'], $refused);

        $refused = $this->refusalOf(fn (): \Foresi\Invoicing\Application\DocumentRate => $rates->of($this->euro(), Currency::of('USD'), Currency::of('CZK'), null, null, new \DateTimeImmutable('2026-11-01')));
        self::assertSame(['invoice.problem.exchange_rate_unavailable'], $refused);
    }

    /**
     * @param array<string, mixed> $overrides
     */
    private function euro(array $overrides = []): InvoiceInput
    {
        $euro = Currency::of('EUR');
        $line = new LineInput('Work', Quantity::fromString('1'), 'h', Money::of('100.00', $euro), PriceType::WithoutVat, TaxTreatment::Standard, VatRateKind::Base, null, Percent::fromString('0'));

        return $this->input([$line], ['currency' => $euro, 'variableSymbol' => '', ...$overrides]);
    }

    /**
     * @template T of object
     *
     * @param class-string<T>      $class
     * @param array<string, mixed> $given
     *
     * @return T
     */
    private function built(string $class, array $given): object
    {
        $reflection = new \ReflectionClass($class);
        $arguments = [];
        foreach ($reflection->getConstructor()?->getParameters() ?? [] as $parameter) {
            $type = $parameter->getType();
            $arguments[] = $given[$parameter->getName()] ?? ($type instanceof \ReflectionNamedType ? self::getContainer()->get($type->getName()) : null);
        }

        return $reflection->newInstanceArgs($arguments);
    }
}
