<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Support;

use Foresi\Invoicing\Contract\DocumentLine;
use Foresi\Invoicing\Contract\Percent;
use Foresi\Invoicing\Contract\PriceType;
use Foresi\Invoicing\Contract\Quantity;
use Foresi\Invoicing\Contract\TaxTreatment;
use Foresi\Shared\Domain\Money;

/**
 * A line of a document in PeppolDocuments, its amounts given as they are stored.
 */
final readonly class PeppolLine implements DocumentLine
{
    public function __construct(
        private string $text,
        private Quantity $quantity,
        private string $unit,
        private Money $price,
        private PriceType $priceType,
        private TaxTreatment $treatment,
        private ?Percent $rate,
        private Percent $discount,
        private Money $unitNet,
        private Money $net,
        private Money $vat,
        private ?string $deducts,
    ) {
    }

    public function deducts(): ?string
    {
        return $this->deducts;
    }

    public function text(): string
    {
        return $this->text;
    }

    public function quantity(): Quantity
    {
        return $this->quantity;
    }

    public function unit(): string
    {
        return $this->unit;
    }

    public function price(): Money
    {
        return $this->price;
    }

    public function priceType(): PriceType
    {
        return $this->priceType;
    }

    public function treatment(): TaxTreatment
    {
        return $this->treatment;
    }

    public function supplyCode(): ?string
    {
        return null;
    }

    public function rate(): ?Percent
    {
        return $this->rate;
    }

    public function discount(): Percent
    {
        return $this->discount;
    }

    public function unitNet(): Money
    {
        return $this->unitNet;
    }

    public function net(): Money
    {
        return $this->net;
    }

    public function vat(): Money
    {
        return $this->vat;
    }

    public function gross(): Money
    {
        return $this->net->plus($this->vat);
    }
}
