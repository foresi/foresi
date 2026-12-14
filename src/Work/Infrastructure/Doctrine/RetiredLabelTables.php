<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Work\Infrastructure\Doctrine;

use Doctrine\DBAL\Schema\AbstractAsset;
use Doctrine\DBAL\Schema\AbstractNamedObject;

/**
 * The tables of the labels, whose tasks' labels became tags (spec 36.18), stay one
 * release as they were, so every instance has copied them first; no entity maps
 * them any more, so the schema of the entities leaves them out. The next release
 * drops them.
 */
final readonly class RetiredLabelTables
{
    public const array TABLES = ['label', 'task_label'];

    public function __invoke(mixed $asset): bool
    {
        $name = match (true) {
            $asset instanceof AbstractNamedObject => $asset->getObjectName()->toString(),
            $asset instanceof AbstractAsset => $asset->getName(),
            default => \is_string($asset) ? $asset : '',
        };

        // "label" is a keyword of SQL, so a platform may give its name quoted.
        return !\in_array(trim($name, '"`[]'), self::TABLES, true);
    }
}
