<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\DocumentTemplates\Application\View;

use Foresi\DocumentTemplates\Domain\DocumentStatus;
use Foresi\Shared\Application\View\DefaultView;
use Foresi\Shared\Application\View\Field;
use Foresi\Shared\Application\View\FieldType;
use Foresi\Shared\Application\View\ListDefinition;
use Foresi\Shared\Application\View\ListDefinitionSource;
use Foresi\Shared\Application\View\ListFields;

/**
 * The documents of a record, on another module's screen such as a contact's Documents tab, as a
 * list with views (docs/design/list-pages.md, rule 10): one list for every record, the record the
 * context of its rows. Its one shipped view is All, every document newest first.
 */
final class RecordDocumentLists implements ListDefinitionSource
{
    public const string KEY = 'document_templates.record_documents';
    public const string TITLE = 'title';
    public const string TYPE = 'type';
    public const string STATUS = 'status';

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
        $statuses = array_map(static fn (DocumentStatus $status): string => $status->value, DocumentStatus::cases());

        return $this->list[$this->fields->audience()] ??= new ListDefinition(self::KEY, $this->fields->of(self::KEY, [
            new Field(self::TITLE, FieldType::Text, 'document_templates.column.title'),
            new Field(self::TYPE, FieldType::Text, 'document_templates.column.type'),
            new Field(self::STATUS, FieldType::Enum, 'document_templates.column.status', options: $statuses, optionLabels: array_combine($statuses, array_map(static fn (string $status): string => 'document_templates.status.'.$status, $statuses))),
        ]), [new DefaultView(ListDefinition::ALL, 'document_templates.record.tab.all', showCount: false, position: 0)]);
    }
}
