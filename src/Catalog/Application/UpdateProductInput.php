<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Catalog\Application;

use Foresi\Catalog\Contract\Field\ProductExtension;
use Foresi\Catalog\Domain\Product;
use Foresi\Shared\Application\Field\CustomFieldsOf;
use Foresi\Shared\Contract\Operation\Field;
use Foresi\Shared\Contract\Operation\Omitted;
use Foresi\Shared\Contract\Operation\Operation;

/**
 * A product changed over the API and MCP (ADR 0032): the fields given change,
 * the rest stay; an optional field sent as null is cleared.
 */
#[Operation(
    name: 'catalog.products.update',
    method: 'PATCH',
    path: '/api/v1/catalog/products/{productId}',
    tool: 'foresi_update_product',
    scope: 'catalog:write',
    title: 'Update a product',
    description: 'Changes the fields given of a product and keeps the rest; an optional field sent as null is cleared, so unit_price null leaves it without a price. Making a recurring product one_off or time_based clears its recurrence_unit, interval and cycles. What other records already copied from the product does not change. tag_ids (by id) or tags (by name, a name of no tag creating it) replaces its tags; add_tags and remove_tags, each names or ids, change only those, and go with neither of the two.',
    response: 'CatalogProduct',
    staffOnly: true,
)]
final readonly class UpdateProductInput
{
    /**
     * @param array<string, mixed>|Omitted $customFields
     * @param list<string>|Omitted         $tagIds
     * @param list<string>|Omitted         $tags
     * @param list<string>|Omitted         $addTags
     * @param list<string>|Omitted         $removeTags
     */
    public function __construct(
        #[Field('The id of the product.', format: 'uuid')]
        public string $productId,
        #[Field('What the product is.', maxLength: Product::MAX_NAME)]
        public string|Omitted $name = new Omitted(),
        #[Field('one_off, recurring or time_based (billed by the hours worked).', enum: ProductRules::BILLING_KINDS)]
        public string|Omitted $billingKind = new Omitted(),
        #[Field('The unit it is sold in; may be empty. For a time_based product the unit is h.', maxLength: Product::MAX_UNIT)]
        public string|Omitted $unit = new Omitted(),
        #[Field('The price of one unit without VAT, a decimal number; null for no price, which a time_based product refuses (its price is the hourly rate).')]
        public string|Omitted|null $unitPrice = new Omitted(),
        #[Field('The currency of the price, an ISO 4217 code such as EUR (GET /api/v1/currencies lists them).', pattern: Field::CURRENCY)]
        public string|Omitted $currency = new Omitted(),
        #[Field('The unit of the period of a recurring product; null for a one_off or time_based product.', enum: ProductRules::UNITS)]
        public string|Omitted|null $recurrenceUnit = new Omitted(),
        #[Field('A recurring product is billed every this many units, 1 to 99.')]
        public int|Omitted|null $interval = new Omitted(),
        #[Field('How many times a recurring product is billed, 1 to 999; null for no end.')]
        public int|Omitted|null $cycles = new Omitted(),
        #[Field('What the product holds.', maxLength: Product::MAX_DESCRIPTION)]
        public string|Omitted $description = new Omitted(),
        #[Field('The custom fields to change, by key, as foresi_list_fields lists them for products; null clears one, a field left out keeps its value.', items: Field::ONE_OBJECT)]
        #[CustomFieldsOf(ProductExtension::RECORD)]
        public array|Omitted $customFields = new Omitted(),
        #[Field('The tags of the product, by id as foresi_list_tags gives them; replaces those it has.', items: 'string')]
        public array|Omitted $tagIds = new Omitted(),
        #[Field('The tags of the product, by name whatever its case; replaces those it has, a name of no tag creating it.', items: 'string')]
        public array|Omitted $tags = new Omitted(),
        #[Field('Tags to add, each a name or an id; a name of no tag creates it. Keeps the others.', items: 'string')]
        public array|Omitted $addTags = new Omitted(),
        #[Field('Tags to take away, each a name or an id; one the product does not carry changes nothing.', items: 'string')]
        public array|Omitted $removeTags = new Omitted(),
    ) {
    }
}
