<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Import\Application\View;

use Foresi\Shared\Application\View\DefaultView;
use Foresi\Shared\Application\View\Field;
use Foresi\Shared\Application\View\FieldType;
use Foresi\Shared\Application\View\ListDefinition;
use Foresi\Shared\Application\View\ListDefinitionSource;
use Foresi\Shared\Application\View\ListFields;

/**
 * The rows of a checked import as a list with views (docs/design/list-pages.md, rule 10): one
 * list for every import, the import and the outcome of the rows their context. Its one shipped
 * view is All, the rows in the order of the file.
 */
final class ImportPreviewLists implements ListDefinitionSource
{
    public const string KEY = 'import.preview';
    public const string ROW = 'row';

    /** @var array<string, ListDefinition> by the audience of the fields (ListFields::audience()) */
    private array $list = [];

    public function __construct(private readonly ListFields $fields)
    {
    }

    public function lists(): iterable
    {
        yield $this->list();
    }

    public function list(): ListDefinition
    {
        return $this->list[$this->fields->audience()] ??= new ListDefinition(self::KEY, $this->fields->of(self::KEY, [
            new Field(self::ROW, FieldType::Number, 'import.check.column_row'),
        ]), [new DefaultView(ListDefinition::ALL, 'import.check.view_all', showCount: false, position: 0)]);
    }
}
