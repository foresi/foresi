<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Import\Application\View;

use Foresi\Import\Domain\ImportMode;
use Foresi\Import\Domain\ImportState;
use Foresi\Shared\Application\View\DefaultView;
use Foresi\Shared\Application\View\Field;
use Foresi\Shared\Application\View\FieldType;
use Foresi\Shared\Application\View\ListDefinition;
use Foresi\Shared\Application\View\ListDefinitionSource;
use Foresi\Shared\Application\View\ListFields;

/**
 * The imports as a list with views (docs/design/list-pages.md, rule 8). Its one shipped view is
 * All, the newest import first.
 */
final class ImportLists implements ListDefinitionSource
{
    public const string KEY = 'import.imports';
    public const string FILE = 'file';
    public const string WHO = 'who';
    public const string TARGET = 'target';
    public const string MODE = 'mode';
    public const string STATE = 'state';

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
        $modes = array_column(ImportMode::cases(), 'value');
        $states = array_column(ImportState::cases(), 'value');

        return $this->list[$this->fields->audience()] ??= new ListDefinition(self::KEY, $this->fields->of(self::KEY, [
            new Field(self::FILE, FieldType::Text, 'import.history.column.file'),
            new Field(self::WHO, FieldType::Text, 'import.history.column.who'),
            new Field(self::TARGET, FieldType::Text, 'import.history.column.target'),
            new Field(self::MODE, FieldType::Enum, 'import.history.column.mode', options: $modes, optionLabels: array_combine($modes, array_map(static fn (string $mode): string => 'import.mode.'.$mode.'.label', $modes))),
            new Field(self::STATE, FieldType::Enum, 'import.history.column.state', options: $states, optionLabels: array_combine($states, array_map(static fn (string $state): string => 'import.state.'.$state, $states))),
        ]), [new DefaultView(ListDefinition::ALL, 'import.history.tab.all', showCount: false, position: 0)]);
    }
}
