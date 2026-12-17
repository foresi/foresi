<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Deals\Integration\Ui\Column;

use Foresi\Deals\Application\View\DealLineLists;
use Foresi\Deals\Infrastructure\Column\DealLineRow;
use Foresi\Shared\Domain\View\AttributeType;
use Foresi\Ui\Contract\Attribute;
use Foresi\Ui\Contract\DataSource;

/**
 * The columns of the lines of a deal, those its page always showed: the line, the quantity, the
 * billing, the project while a line of the deal has one, and the amount.
 */
final readonly class DealLineColumns implements DataSource
{
    public const string LIST = DealLineLists::KEY;
    /** The context key that says whether a line of the deal links a project. */
    public const string PROJECTS = 'projects';

    public function attributes(string $list): iterable
    {
        if (self::LIST !== $list) {
            return [];
        }
        $label = static fn (string $key): string => 'deals.line.column.'.$key;

        return [
            new Attribute('name', $label('name'), AttributeType::Text, static fn (DealLineRow $row): string => $row->line->name(), defaultVisible: true, defaultPosition: 10, cell: static fn (DealLineRow $row): string => $row->line->name(), locked: true, truncate: true),
            new Attribute('quantity', $label('quantity'), AttributeType::Text, static fn (DealLineRow $row): string => $row->quantity, defaultVisible: true, defaultPosition: 20, cell: static fn (DealLineRow $row): string => $row->quantity, phone: false),
            new Attribute('billing', $label('billing'), AttributeType::Text, static fn (DealLineRow $row): string => $row->billing, defaultVisible: true, defaultPosition: 30, cell: static fn (DealLineRow $row): string => $row->billing, phone: false),
            // A deal without a project on any line has no project column to offer.
            new Attribute('project', $label('project'), AttributeType::Text, static fn (DealLineRow $row): string => $row->projectName, defaultVisible: true, defaultPosition: 40, cell: static fn (DealLineRow $row): array|string => $row->project, phone: false, available: static fn (array $context): bool => true === ($context[self::PROJECTS] ?? false)),
            new Attribute('total', $label('total'), AttributeType::Money, static fn (DealLineRow $row): string => $row->total, defaultVisible: true, defaultPosition: 50, cell: static fn (DealLineRow $row): string => $row->total),
        ];
    }
}
