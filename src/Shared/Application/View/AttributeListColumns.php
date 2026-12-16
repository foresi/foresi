<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Shared\Application\View;

use Foresi\Shared\Contract\View\ListAttribute;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The columns of a list as the API and MCP describe it (spec D-display-9): one per attribute
 * (AttributeListFields) in its default order, labelled in English whatever the language of the
 * screens, with or without them.
 */
final readonly class AttributeListColumns implements ListColumnCatalog
{
    public function __construct(private AttributeListFields $attributes, private TranslatorInterface $translator)
    {
    }

    public function columns(string $listKey): array
    {
        return array_map(fn (ListAttribute $attribute): array => [
            'key' => $attribute->key,
            'label' => $this->translator->trans($attribute->label, locale: 'en'),
            'sortable' => $attribute->sortable(),
            'default' => $attribute->defaultVisible,
            'locked' => $attribute->locked,
        ], $this->attributes->attributes($listKey));
    }

    public function key(string $listKey, string $name): ?string
    {
        return $this->attributes->key($listKey, $name);
    }
}
