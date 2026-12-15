<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Catalog\Integration\Tags;

use Foresi\Catalog\Application\CatalogAccess;
use Foresi\Catalog\Application\CatalogStore;
use Foresi\Catalog\Contract\Event\ProductUpdated;
use Foresi\Catalog\Domain\Product;
use Foresi\Catalog\Infrastructure\Controller\ProductController;
use Foresi\Shared\Contract\Event\EventRecorder;
use Foresi\Shared\Domain\Id;
use Foresi\Tags\Contract\TagAuditRoot;
use Foresi\Tags\Contract\TagTarget;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * The products carry the firm's tags (spec 36.18): the owners and members of the
 * firm, who work with its catalog, see and change them, an archived product's too.
 * Each change is in the product's history and names the field "tags" in its
 * catalog.product.updated.
 */
final readonly class ProductTagTarget implements TagTarget
{
    public const string KIND = 'product';

    public function __construct(
        private CatalogAccess $access,
        private CatalogStore $store,
        private EventRecorder $events,
        private UrlGeneratorInterface $urls,
    ) {
    }

    public function kinds(): array
    {
        return [self::KIND];
    }

    public function kindLabel(string $kind): string
    {
        return 'catalog.products.title';
    }

    public function canSee(string $kind, string $id): bool
    {
        return $this->access->mayWork() && $this->product($kind, $id) instanceof Product;
    }

    public function canTag(string $kind, string $id): bool
    {
        return $this->canSee($kind, $id);
    }

    public function label(string $kind, string $id): ?string
    {
        return $this->product($kind, $id)?->name();
    }

    public function url(string $kind, string $id): ?string
    {
        return $this->product($kind, $id) instanceof Product ? $this->urls->generate(ProductController::PRODUCT_ROUTE, ['id' => $id]) : null;
    }

    public function auditRoot(string $kind, string $id): ?TagAuditRoot
    {
        return self::KIND === $kind ? new TagAuditRoot(Product::class, $id) : null;
    }

    public function tagsChanged(string $kind, string $id): void
    {
        $product = $this->product($kind, $id);
        if ($product instanceof Product) {
            $this->events->record(new ProductUpdated($product->id(), $product->billingKind(), changed: [ProductUpdated::TAGS]));
        }
    }

    private function product(string $kind, string $id): ?Product
    {
        return self::KIND === $kind && Id::isValid($id) ? $this->store->product($id) : null;
    }
}
