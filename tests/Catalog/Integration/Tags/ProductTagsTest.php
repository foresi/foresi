<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Catalog\Integration\Tags;

use Foresi\Catalog\Application\CreateProductInput;
use Foresi\Catalog\Application\ProductQueries;
use Foresi\Catalog\Application\ProductReads;
use Foresi\Catalog\Application\UpdateProductInput;
use Foresi\Catalog\Application\View\ProductLists;
use Foresi\Catalog\Domain\Product;
use Foresi\Catalog\Integration\Tags\ProductTagTarget;
use Foresi\Shared\Application\View\Condition;
use Foresi\Shared\Application\View\FieldType;
use Foresi\Shared\Application\View\ViewFilter;
use Foresi\Shared\Contract\Refused;
use Foresi\Tags\Application\Api\CreateTagInput;
use Foresi\Tags\Application\TagWrites;
use Foresi\Tags\Contract\Tags;
use Foresi\Tags\Contract\TagView;
use Foresi\Tests\Catalog\Support\CatalogTestCase;
use Foresi\Tests\Shared\Support\ScreenAddress;
use Foresi\Tests\Support\Rebuilt;

/**
 * Products carry the firm's tags (spec 36.18): written by ids, names, or by adding and
 * removing some; each change names "tags" in catalog.product.updated; the catalog finds
 * and lists the products by their tags.
 */
final class ProductTagsTest extends CatalogTestCase
{
    public function testAProductIsCreatedWithItsTagsByIdOrByName(): void
    {
        $vip = $this->tag('VIP');

        $byId = $this->writes()->create(new CreateProductInput('Roof audit', tagIds: [$vip]));
        $byName = $this->writes()->create(new CreateProductInput('Gutter repair', tags: ['vip', 'Seasonal']));

        self::assertSame(['VIP'], $this->namesOn($byId));
        self::assertSame(['Seasonal', 'VIP'], $this->namesOn($byName));
    }

    public function testAnUpdateReplacesAddsOrRemovesTheTags(): void
    {
        $product = $this->product();
        $vip = $this->tag('VIP');

        $this->writes()->update(new UpdateProductInput($product->id(), tags: ['VIP', 'Seasonal']));
        self::assertSame(['Seasonal', 'VIP'], $this->namesOn($product));
        $this->writes()->update(new UpdateProductInput($product->id(), addTags: ['Retainer'], removeTags: [$vip]));
        self::assertSame(['Retainer', 'Seasonal'], $this->namesOn($product));
        $this->writes()->update(new UpdateProductInput($product->id(), tagIds: []));
        self::assertSame([], $this->namesOn($product));
        // A write that names no tags leaves them.
        $this->writes()->update(new UpdateProductInput($product->id(), tags: ['VIP']));
        $this->writes()->update(new UpdateProductInput($product->id(), name: 'Roof inspection'));
        self::assertSame(['VIP'], $this->namesOn($product));
    }

    public function testAWriteThatMixesTheWaysIsRefusedAndStoresNothing(): void
    {
        $product = $this->product();

        try {
            $this->writes()->update(new UpdateProductInput($product->id(), name: 'Roof inspection', tags: ['VIP'], addTags: ['Seasonal']));
            self::fail('Mixed tag keys were taken.');
        } catch (Refused $refused) {
            self::assertSame('tags_conflict', $refused->reason());
        }

        $this->em->clear();
        self::assertSame('Roof audit', $this->em->find(Product::class, $product->id())?->name());
        self::assertSame([], $this->namesOn($product));
    }

    public function testWithoutTheTagsModuleAWriteThatNamesTagsIsRefusedAndAFilterFindsNothing(): void
    {
        $writes = Rebuilt::with($this->writes(), 'tags', null);
        $product = $writes->create(new CreateProductInput('Roof audit'));
        $writes->update(new UpdateProductInput($product->id(), name: 'Roof inspection'));
        self::assertSame('Roof inspection', $product->name());

        foreach ([
            static fn () => $writes->create(new CreateProductInput('Gutter repair', tags: ['VIP'])),
            static fn () => $writes->create(new CreateProductInput('Gutter repair', tagIds: [])),
            static fn () => $writes->update(new UpdateProductInput($product->id(), addTags: ['VIP'])),
            static fn () => $writes->update(new UpdateProductInput($product->id(), removeTags: ['VIP'])),
        ] as $write) {
            try {
                $write();
                self::fail('A write naming tags was taken without the Tags module.');
            } catch (Refused $refused) {
                self::assertSame('tags_unavailable', $refused->reason());
            }
        }

        $reads = Rebuilt::with(self::getContainer()->get(ProductReads::class), 'tags', null);
        self::assertSame([], $reads->search('', false, ['VIP']));
        self::assertCount(1, $reads->search('', false));
    }

    public function testAChangeOfTheTagsNamesThemInTheUpdatedEvent(): void
    {
        $product = $this->product();

        $this->writes()->update(new UpdateProductInput($product->id(), tags: ['VIP']));
        $this->writes()->update(new UpdateProductInput($product->id(), tags: ['VIP']));

        self::assertSame([
            ['product_id' => $product->id(), 'billing_kind' => 'one_off', 'custom_fields' => [], 'changed' => []],
            ['product_id' => $product->id(), 'billing_kind' => 'one_off', 'custom_fields' => [], 'changed' => ['tags']],
            ['product_id' => $product->id(), 'billing_kind' => 'one_off', 'custom_fields' => [], 'changed' => []],
        ], $this->events('catalog.product.updated'), 'the same tags again change nothing');
    }

    public function testTheStaffTagAProductAndAGuestNone(): void
    {
        $product = $this->product();
        $target = self::getContainer()->get(ProductTagTarget::class);

        self::assertSame(['product'], $target->kinds());
        self::assertSame('catalog.products.title', $target->kindLabel('product'));
        self::assertTrue($target->canSee('product', $product->id()));
        self::assertTrue($target->canTag('product', $product->id()));
        self::assertSame('Roof audit', $target->label('product', $product->id()));
        self::assertSame(ScreenAddress::of('/catalog/products/'.$product->id()), $target->url('product', $product->id()));
        self::assertSame([Product::class, $product->id()], [$target->auditRoot('product', $product->id())?->class, $target->auditRoot('product', $product->id())?->id]);
        foreach (['contact' => $product->id(), 'product' => 'not-an-id'] as $kind => $id) {
            self::assertFalse($target->canTag($kind, $id));
            self::assertNull($target->label($kind, $id));
            self::assertNull($target->url($kind, $id));
        }
        self::assertNull($target->auditRoot('contact', $product->id()));
        $target->tagsChanged('contact', $product->id());
        self::assertSame([], $this->events('catalog.product.updated'));

        $this->signIn($this->guest);
        self::assertFalse($target->canSee('product', $product->id()));
        self::assertFalse($target->canTag('product', $product->id()));
    }

    public function testTheCatalogFindsTheProductsThatCarryAnyOfTheTags(): void
    {
        $audit = $this->writes()->create(new CreateProductInput('Roof audit', tags: ['VIP']));
        $repair = $this->writes()->create(new CreateProductInput('Gutter repair', tags: ['Seasonal']));
        $this->writes()->create(new CreateProductInput('Chimney sweep'));
        $reads = self::getContainer()->get(ProductReads::class);
        $names = static fn (array $products): array => array_map(static fn (mixed $product): string => $product instanceof Product ? $product->name() : '', $products);

        self::assertSame(['Gutter repair', 'Roof audit'], $names($reads->search('', false, ['vip', $this->idOf('Seasonal')])));
        self::assertSame(['Roof audit'], $names($reads->search('roof', false, ['VIP', 'Seasonal'])));
        self::assertSame([], $names($reads->search('', false, ['Nobody'])));
        self::assertSame(['Chimney sweep', 'Gutter repair', 'Roof audit'], $names($reads->search('', false, null)));
        self::assertSame([['Seasonal'], ['VIP']], [$this->namesOn($repair), $this->namesOn($audit)]);
        self::assertNull(ProductReads::tagValues(null));
        self::assertNull(ProductReads::tagValues(' '));
        self::assertSame(['VIP', 'Q1'], ProductReads::tagValues(' VIP , ,Q1'));
    }

    public function testTheListFiltersByTheTags(): void
    {
        $this->writes()->create(new CreateProductInput('Roof audit', tags: ['VIP']));
        $this->writes()->create(new CreateProductInput('Gutter repair', tags: ['Seasonal']));
        $this->writes()->create(new CreateProductInput('Chimney sweep'));
        $field = self::getContainer()->get(ProductLists::class)->list()->field('tags');
        self::assertSame([FieldType::Reference, 'tag', 'catalog.product.field.tags'], [$field?->type, $field?->source, $field?->label]);
        $queries = self::getContainer()->get(ProductQueries::class);
        $names = static fn (Condition $condition): array => array_map(static fn (Product $product): string => $product->name(), $queries->index(ViewFilter::all($condition)));

        self::assertSame(['Gutter repair', 'Roof audit'], $names(new Condition('tags', 'is_any_of', [$this->idOf('VIP'), $this->idOf('Seasonal')])));
        self::assertSame(['Chimney sweep', 'Gutter repair'], $names(new Condition('tags', 'is_not', $this->idOf('VIP'))));
        self::assertSame(['Chimney sweep'], $names(new Condition('tags', 'is_empty')));
    }

    private function tag(string $name): string
    {
        return self::getContainer()->get(TagWrites::class)->create(new CreateTagInput($name))->id();
    }

    private function idOf(string $name): string
    {
        foreach (self::getContainer()->get(Tags::class)->all() as $tag) {
            if ($tag->name === $name) {
                return $tag->id;
            }
        }
        self::fail('No tag '.$name);
    }

    /**
     * @return list<string>
     */
    private function namesOn(Product $product): array
    {
        return array_map(static fn (TagView $tag): string => $tag->name, self::getContainer()->get(Tags::class)->of('product', [$product->id()])[$product->id()] ?? []);
    }
}
