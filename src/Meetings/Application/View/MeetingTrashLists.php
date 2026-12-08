<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Meetings\Application\View;

use Foresi\Shared\Application\View\DefaultView;
use Foresi\Shared\Application\View\Field;
use Foresi\Shared\Application\View\FieldType;
use Foresi\Shared\Application\View\ListDefinition;
use Foresi\Shared\Application\View\ListDefinitionSource;
use Foresi\Shared\Application\View\ListFields;

/**
 * The meetings in the trash as a list with views (docs/design/list-pages.md, rule 8). Its one
 * shipped view is All, every meeting in the trash the person sees, the last deleted first.
 */
final class MeetingTrashLists implements ListDefinitionSource
{
    public const string KEY = 'meetings.trash';
    public const string TITLE = 'title';
    public const string HELD_ON = 'held_on';
    public const string DELETED_AT = 'deleted_at';

    private ?ListDefinition $list = null;

    public function __construct(private readonly ListFields $fields)
    {
    }

    public function lists(): iterable
    {
        yield $this->list();
    }

    public function list(): ListDefinition
    {
        return $this->list ??= new ListDefinition(self::KEY, $this->fields->of(self::KEY, [
            new Field(self::TITLE, FieldType::Text, 'meetings.meetings.column.title'),
            new Field(self::HELD_ON, FieldType::Date, 'meetings.meetings.column.held_on'),
            new Field(self::DELETED_AT, FieldType::Date, 'meetings.trash.column.deleted_at'),
        ]), [new DefaultView(ListDefinition::ALL, 'meetings.trash.tab.all', showCount: false, position: 0)]);
    }
}
