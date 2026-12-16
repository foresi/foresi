<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Catalog\Infrastructure\Api;

use Foresi\Catalog\Application\ProductTags;
use Foresi\Catalog\Contract\Field\ProductExtension;
use Foresi\Catalog\Domain\Product;
use Foresi\Shared\Application\Field\CustomFieldPayload;

/**
 * Products as the REST API and the MCP tools answer them: CatalogJson with their
 * custom fields (ADR 0045) and their tags (spec 36.18), each {id, name, colour},
 * none where the Tags module is not installed; each read in one go for all of them.
 */
final readonly class ProductPayload
{
    public function __construct(private CustomFieldPayload $customFields, private ?ProductTags $tags = null)
    {
    }

    /**
     * @param list<Product> $products
     *
     * @return list<array<string, mixed>>
     */
    public function many(array $products): array
    {
        $ids = array_map(static fn (Product $product): string => $product->id(), $products);
        $tags = !$this->tags instanceof ProductTags || [] === $ids ? [] : $this->tags->of($ids);
        $rows = array_map(static fn (Product $product): array => CatalogJson::product($product) + ['tags' => $tags[$product->id()] ?? []], $products);

        return $this->customFields->attach(ProductExtension::RECORD, $rows);
    }

    /**
     * @return array<string, mixed>
     */
    public function one(Product $product): array
    {
        return $this->many([$product])[0];
    }
}
