<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\DocumentTemplates\Application\View;

use Foresi\DocumentTemplates\Application\DocumentsStore;
use Foresi\DocumentTemplates\Domain\DocumentStatus;
use Foresi\Shared\Application\View\Condition;
use Foresi\Shared\Application\View\DefaultView;
use Foresi\Shared\Application\View\Field;
use Foresi\Shared\Application\View\FieldType;
use Foresi\Shared\Application\View\ListDefinition;
use Foresi\Shared\Application\View\ListDefinitionSource;
use Foresi\Shared\Application\View\ListFields;
use Foresi\Shared\Application\View\ViewFilter;

/**
 * The documents under Sales as a list with views (docs/design/list-pages.md): All, newest first,
 * and the trash, whose documents show only while a condition asks for them. Its quick filters are
 * the type and the status; the types are those there are now, archived ones too.
 */
final class DocumentLists implements ListDefinitionSource
{
    public const string KEY = 'document_templates.documents';
    public const string TITLE = 'title';
    public const string TYPE = 'type';
    public const string STATUS = 'status';
    public const string CREATED = 'created';
    public const string TRASHED = 'trashed';
    /** The slug of the view of the trash. */
    public const string TRASH = 'trash';

    /** @var array<string, ListDefinition> by the audience of the fields (ListFields::audience()) and the types */
    private array $list = [];

    public function __construct(private readonly ListFields $fields, private readonly DocumentsStore $store)
    {
    }

    public function lists(): iterable
    {
        yield $this->list();
    }

    public function list(): ListDefinition
    {
        $types = [];
        foreach ($this->store->types(true) as $type) {
            $types[$type->id()] = $type->name();
        }
        $statuses = array_map(static fn (DocumentStatus $status): string => $status->value, DocumentStatus::cases());

        return $this->list[$this->fields->audience().json_encode($types, \JSON_THROW_ON_ERROR)] ??= new ListDefinition(self::KEY, $this->fields->of(self::KEY, [
            new Field(self::TITLE, FieldType::Text, 'document_templates.column.title'),
            // A type's name is the firm's own text, not a translation key: the translator gives it back as it is.
            ...[] === $types ? [] : [new Field(self::TYPE, FieldType::Enum, 'document_templates.column.type', options: array_map(strval(...), array_keys($types)), optionLabels: $types)],
            new Field(self::STATUS, FieldType::Enum, 'document_templates.column.status', options: $statuses, optionLabels: array_combine($statuses, array_map(static fn (string $status): string => 'document_templates.status.'.$status, $statuses))),
            new Field(self::CREATED, FieldType::Date, 'document_templates.column.created'),
            new Field(self::TRASHED, FieldType::Boolean, 'document_templates.filter.trashed'),
        ]), [
            new DefaultView(ListDefinition::ALL, 'document_templates.list.tab.all', showCount: false, position: 0),
            new DefaultView(self::TRASH, 'document_templates.list.tab.trash', ViewFilter::all(new Condition(self::TRASHED, 'is', true)), showCount: false, position: 1),
        ], [] === $types ? [self::STATUS] : [self::TYPE, self::STATUS]);
    }
}
