<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Catalog\Application;

use Foresi\Catalog\Contract\BillingKind;
use Foresi\Catalog\Contract\Event\ProductArchived;
use Foresi\Catalog\Contract\Event\ProductCreated;
use Foresi\Catalog\Contract\Event\ProductRestored;
use Foresi\Catalog\Contract\Event\ProductUpdated;
use Foresi\Catalog\Contract\Field\ProductExtension;
use Foresi\Catalog\Domain\Product;
use Foresi\Instance\Application\InstanceClock;
use Foresi\Shared\Application\Field\CustomFieldWrites;
use Foresi\Shared\Application\Field\FieldRefused;
use Foresi\Shared\Contract\Event\EventRecorder;
use Foresi\Shared\Contract\Operation\Omitted;
use Foresi\Shared\Contract\Refused;
use Foresi\Shared\Domain\Money;
use Foresi\Shared\Domain\MoneyFormat;

/**
 * The writes of the catalog, from its screens, the API and MCP alike (ADR 0032).
 * Each runs in one unit of work with its catalog.product event, and only the
 * owners and members of the organisation write. Archiving an archived product,
 * or restoring one that is not, changes nothing and records nothing. The custom
 * fields of a product (ADR 0045) come from its screens beside the input, which the
 * API does not carry yet: they are written in the same unit of work, and
 * catalog.product.updated names the keys that changed. Its tags (spec 36.18), where
 * the Tags module is installed, are written in the same unit of work too, by ids, by
 * names or by adding and removing some (D6); their change records its own
 * catalog.product.updated naming "tags".
 */
final readonly class ProductWrites
{
    public function __construct(
        private CatalogAccess $access,
        private ProductRules $rules,
        private CatalogStore $store,
        private CatalogWork $work,
        private EventRecorder $events,
        private InstanceClock $clock,
        private CustomFieldWrites $customFields,
        private ?ProductTags $tags = null,
    ) {
    }

    /**
     * @param array<string, mixed>|null $customFields the custom fields by key, each required one with a value; null when the caller offers none
     *
     * @throws CatalogRefused
     * @throws FieldRefused   nothing is stored
     * @throws Refused        of the Tags module, nothing is stored
     */
    public function create(CreateProductInput $input, ?array $customFields = null): Product
    {
        $this->access->denyUnlessStaff();
        $terms = $this->rules->terms(new ProductDraft($input->name, $input->description, $input->unit, $input->unitPrice, $input->currency, $input->billingKind, $input->recurrenceUnit, $input->interval, $input->cycles));

        return $this->work->run(function () use ($terms, $customFields, $input): Product {
            $product = new Product($terms, $this->now());
            $this->store->add($product);
            if (null !== $customFields) {
                $this->customFields->write(ProductExtension::RECORD, $product->id(), $customFields, true);
            }
            $this->events->record(new ProductCreated($product->id(), $product->billingKind()));
            $this->changeTags($product->id(), $input->tagIds, $input->tags, new Omitted(), new Omitted());

            return $product;
        });
    }

    /**
     * @param array<string, mixed>|null $customFields the custom fields to change by key, null clearing one; null when the caller offers none
     *
     * @throws CatalogRefused
     * @throws FieldRefused   nothing is stored
     * @throws Refused        of the Tags module, nothing is stored
     */
    public function update(UpdateProductInput $input, ?array $customFields = null): Product
    {
        return $this->work->run(function () use ($input, $customFields): Product {
            $product = $this->product($input->productId);
            $kind = $this->given($input->billingKind, $product->billingKind()->value);
            // A product made one-off or time-based keeps no recurrence, unless the input sends one, which is refused.
            $recurs = BillingKind::Recurring->value === $kind;
            $price = $product->unitPrice();
            $product->change($this->rules->terms(new ProductDraft(
                $this->given($input->name, $product->name()),
                $this->given($input->description, $product->description()),
                $this->given($input->unit, $product->unit()),
                $this->given($input->unitPrice, $price instanceof Money ? $this->decimal($price) : null),
                $this->given($input->currency, $price?->currency()->code() ?? 'CZK'),
                $kind,
                $this->given($input->recurrenceUnit, $recurs ? $product->recurrenceUnit()?->value : null),
                $this->given($input->interval, $recurs ? $product->interval() : null),
                $this->given($input->cycles, $recurs ? $product->cycles() : null),
            )));
            $changed = null === $customFields ? [] : $this->customFields->write(ProductExtension::RECORD, $product->id(), $customFields, false);
            $this->events->record(new ProductUpdated($product->id(), $product->billingKind(), $changed));
            $this->changeTags($product->id(), $input->tagIds, $input->tags, $input->addTags, $input->removeTags);

            return $product;
        });
    }

    /**
     * @throws CatalogRefused
     */
    public function archive(ArchiveProductInput $input): Product
    {
        return $this->work->run(function () use ($input): Product {
            $product = $this->product($input->productId);
            if ($product->archive($this->now())) {
                $this->events->record(new ProductArchived($product->id(), $product->billingKind()));
            }

            return $product;
        });
    }

    /**
     * @throws CatalogRefused
     */
    public function restore(RestoreProductInput $input): Product
    {
        return $this->work->run(function () use ($input): Product {
            $product = $this->product($input->productId);
            if ($product->restore()) {
                $this->events->record(new ProductRestored($product->id(), $product->billingKind()));
            }

            return $product;
        });
    }

    /**
     * A write of a product's tags (spec 36.18, D6), when it names any; refused where the
     * Tags module is not installed.
     *
     * @param list<string>|Omitted $ids
     * @param list<string>|Omitted $names
     * @param list<string>|Omitted $add
     * @param list<string>|Omitted $remove
     *
     * @throws CatalogRefused tags_unavailable
     * @throws Refused        of the Tags module
     */
    private function changeTags(string $productId, array|Omitted $ids, array|Omitted $names, array|Omitted $add, array|Omitted $remove): void
    {
        $add = $add instanceof Omitted ? [] : $add;
        $remove = $remove instanceof Omitted ? [] : $remove;
        if ($ids instanceof Omitted && $names instanceof Omitted && [] === $add && [] === $remove) {
            return;
        }
        $tags = $this->tags ?? throw CatalogRefused::tagsUnavailable();
        $current = array_map(static fn (array $tag): string => $tag['id'], $tags->of([$productId])[$productId] ?? []);
        $tags->set($productId, $tags->changed($current, $ids instanceof Omitted ? null : $ids, $names instanceof Omitted ? null : $names, $add, $remove));
    }

    /**
     * @throws CatalogRefused forbidden, not_found
     */
    private function product(string $id): Product
    {
        $this->access->denyUnlessStaff();

        return $this->store->product($id) ?? throw CatalogRefused::notFound();
    }

    /**
     * The moment of a write, from the instance's clock, kept in UTC as every stored moment.
     */
    private function now(): \DateTimeImmutable
    {
        return \DateTimeImmutable::createFromInterface($this->clock->clock()->now())->setTimezone(new \DateTimeZone('UTC'));
    }

    /**
     * @template T
     *
     * @param T|Omitted $value
     * @param T         $current
     *
     * @return T
     */
    private function given(mixed $value, mixed $current): mixed
    {
        return $value instanceof Omitted ? $current : $value;
    }

    /**
     * An amount as the decimal the rules read back, such as "1500.50" or "1500" in yen. A
     * stored price is never negative.
     */
    private function decimal(Money $money): string
    {
        return MoneyFormat::decimal($money);
    }
}
