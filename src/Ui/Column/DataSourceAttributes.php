<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Ui\Column;

use Foresi\Shared\Contract\View\ListAttributeSource;
use Foresi\Ui\Contract\DataSource;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * The data of the attributes the screens' data sources declare (DataSource), as
 * list attributes, so the fields and the API's columns of a list come from one catalogue
 * (AttributeListFields) whichever contract a module declares them in. Without the screens they
 * are absent, as the data sources are.
 */
final readonly class DataSourceAttributes implements ListAttributeSource
{
    /**
     * @param iterable<DataSource> $sources
     */
    public function __construct(
        #[AutowireIterator(DataSource::TAG)]
        private iterable $sources = [],
    ) {
    }

    public function attributes(string $list): iterable
    {
        foreach ($this->sources as $source) {
            foreach ($source->attributes($list) as $attribute) {
                yield $attribute->data();
            }
        }
    }
}
