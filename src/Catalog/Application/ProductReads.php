<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Catalog\Application;

use Foresi\Catalog\Domain\Product;

/**
 * The products as the catalog's own screens, the API and MCP read them: only
 * the owners and members of the organisation.
 */
final readonly class ProductReads
{
    /** The longest text a search looks for. */
    public const int MAX_TEXT = 100;

    public function __construct(private CatalogAccess $access, private CatalogStore $store, private ?ProductTags $tags = null)
    {
    }

    /**
     * @throws CatalogRefused forbidden, not_found
     */
    public function one(string $id): Product
    {
        $this->access->denyUnlessStaff();

        return $this->store->product($id) ?? throw CatalogRefused::notFound();
    }

    /**
     * @param list<string>|null $tags names or ids of tags, whatever the case of a name: a product
     *                                that carries any of them (spec 36.18); null for any product
     *
     * @return list<Product>
     *
     * @throws CatalogRefused forbidden
     */
    public function search(string $text, bool $includeArchived = false, ?array $tags = null): array
    {
        $this->access->denyUnlessStaff();
        $tagged = null;
        if (null !== $tags) {
            // A filter that names no tag there is finds nothing, as no product carries it.
            if (!$this->tags instanceof ProductTags) {
                return [];
            }
            $ids = $this->tags->matching($tags);
            if ([] === $ids) {
                return [];
            }
            [$within, $tag] = $this->tags->filter('p');
            $tagged = [$within, $tag, $ids];
        }

        return $this->store->search(self::searchText($text), $includeArchived, $tagged);
    }

    /**
     * The values of a filter by tags, as the REST API and MCP send it: comma separated, each
     * trimmed; null for none.
     *
     * @return list<string>|null
     */
    public static function tagValues(?string $filter): ?array
    {
        if (null === $filter || '' === trim($filter)) {
            return null;
        }

        return array_values(array_filter(array_map(trim(...), explode(',', $filter)), static fn (string $value): bool => '' !== $value));
    }

    /**
     * The text a search looks for: trimmed and cut to MAX_TEXT characters.
     */
    public static function searchText(string $text): string
    {
        return mb_substr(trim($text), 0, self::MAX_TEXT);
    }
}
