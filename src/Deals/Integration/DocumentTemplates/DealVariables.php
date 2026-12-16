<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Deals\Integration\DocumentTemplates;

use Foresi\Deals\Application\DealDetail;
use Foresi\Deals\Application\DealReads;
use Foresi\Deals\Application\DealTags;
use Foresi\Deals\Application\SalesRefused;
use Foresi\Deals\Contract\Field\DealExtension;
use Foresi\Deals\Contract\SalesRecords;
use Foresi\Deals\Domain\DealLine;
use Foresi\Deals\Infrastructure\Screen\DealScreen;
use Foresi\DocumentTemplates\Contract\DocumentVariableSource;
use Foresi\DocumentTemplates\Contract\VariableDefinition;
use Foresi\Shared\Application\Field\CustomFieldTemplates;
use Foresi\Shared\Domain\Money;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The deal a document links to under {{ deal.* }}: the first link of kind
 * "deal". Without one, or when that deal is in the trash or gone, the source
 * does not apply and Documents names the deal variables the template misses.
 * Amounts, quantities and the billing period are written as the deal's page
 * writes them, in the language of the person generating the document:
 * "12 000,00 Kč", "Every month, no end". The totals hold one row per currency,
 * never converted; a monthly total that had to put a weekly or daily line on a
 * month's terms starts with "≈". With the Tags module, the deal's tags are rows
 * with the name of each, by name (spec 36.18). The deal's custom fields that
 * allow templates are under deal.custom.
 */
final readonly class DealVariables implements DocumentVariableSource
{
    public function __construct(private DealReads $reads, private DealScreen $screen, private TranslatorInterface $translator, private CustomFieldTemplates $custom, private ?DealTags $tags = null)
    {
    }

    public function prefix(): string
    {
        return 'deal';
    }

    public function definitions(): array
    {
        return [
            $this->definition('title', 'Roof audit for the warehouse'),
            $this->definition('owner', 'Jana Example'),
            $this->definition('stage', 'Proposal'),
            $this->definition('status', 'Open'),
            $this->definition('lines', [
                ['name' => 'Roof audit', 'unit' => 'piece', 'quantity' => '1', 'unit_price' => '12 000,00 Kč', 'billing_period' => 'One-off'],
                ['name' => 'Maintenance', 'unit' => 'month', 'quantity' => '1', 'unit_price' => '1 500,00 Kč', 'billing_period' => 'Every month, no end'],
            ]),
            $this->definition('one_off_totals', [['currency' => 'CZK', 'amount' => '12 000,00 Kč']]),
            $this->definition('monthly_totals', [['currency' => 'CZK', 'amount' => '1 500,00 Kč']]),
            $this->definition('hourly_lines', [['name' => 'Consulting', 'rate' => '1 200,00 Kč', 'expected_hours' => '40', 'expected_amount' => '48 000,00 Kč']]),
            ...($this->tags instanceof DealTags ? [$this->definition('tags', [['name' => 'Renewal'], ['name' => 'Q1']])] : []),
            ...array_map(static fn (array $field): VariableDefinition => new VariableDefinition($field['name'], $field['label'], $field['example']), $this->custom->definitions(DealExtension::RECORD)),
        ];
    }

    public function values(array $links): ?array
    {
        $detail = null;
        foreach ($links as $link) {
            if (SalesRecords::KIND === $link->kind) {
                $detail = $this->detail($link->id);
                break;
            }
        }
        if (!$detail instanceof DealDetail || $detail->deal->isTrashed()) {
            return null;
        }
        $deal = $detail->deal;

        return [
            'title' => $deal->title(),
            'owner' => $this->screen->owner($deal->ownerUserId()),
            'stage' => $this->screen->stage($detail->stage),
            'status' => $this->screen->status($deal)['label'],
            'lines' => array_map(fn (DealLine $line): array => [
                'name' => $line->name(),
                'unit' => $line->unit(),
                'quantity' => null === $line->quantity() ? '' : $this->screen->quantity($line->quantity()),
                'unit_price' => $line->unitPrice() instanceof Money ? $this->screen->money($line->unitPrice()) : '',
                'billing_period' => $this->screen->billing($line),
            ], $detail->lines),
            'one_off_totals' => $this->totals($detail->value->oneOff, ''),
            'monthly_totals' => $this->totals($detail->value->monthly, $detail->value->approximate ? '≈ ' : ''),
            'hourly_lines' => $this->hourlyLines($detail),
        ] + ($this->tags instanceof DealTags ? ['tags' => array_map(static fn (array $tag): array => ['name' => $tag['name']], $this->tags->on($deal->id()))] : [])
            + $this->custom->values(DealExtension::RECORD, $deal->id());
    }

    private function detail(string $id): ?DealDetail
    {
        if (!Uuid::isValid($id)) {
            return null;
        }
        try {
            return $this->reads->deal($id);
        } catch (SalesRefused) {
            return null;
        }
    }

    /**
     * @param array<string, Money> $amounts by currency code
     *
     * @return list<array{currency: string, amount: string}>
     */
    private function totals(array $amounts, string $before): array
    {
        $rows = [];
        foreach ($amounts as $code => $amount) {
            $rows[] = ['currency' => $code, 'amount' => $before.$this->screen->money($amount)];
        }

        return $rows;
    }

    /**
     * The hourly lines with a rate, by currency and then in the order of the
     * lines: the rate per hour and, with expected hours, those hours and what
     * they make.
     *
     * @return list<array{name: string, rate: string, expected_hours: string, expected_amount: string}>
     */
    private function hourlyLines(DealDetail $detail): array
    {
        $rows = [];
        foreach ($detail->value->hourly as $lines) {
            foreach ($lines as $line) {
                $rows[] = [
                    'name' => $line->name,
                    'rate' => $this->screen->money($line->rate),
                    'expected_hours' => null === $line->expectedHours ? '' : $this->screen->quantity($line->expectedHours),
                    'expected_amount' => $line->expectedAmount instanceof Money ? $this->screen->money($line->expectedAmount) : '',
                ];
            }
        }

        return $rows;
    }

    /**
     * @param string|list<array<string, string>> $example
     */
    private function definition(string $name, string|array $example): VariableDefinition
    {
        return new VariableDefinition($name, $this->translator->trans('deals.document_variable.deal.'.$name), $example);
    }
}
