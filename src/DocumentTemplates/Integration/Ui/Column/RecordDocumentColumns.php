<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\DocumentTemplates\Integration\Ui\Column;

use Foresi\DocumentTemplates\Application\View\RecordDocumentLists;
use Foresi\DocumentTemplates\Infrastructure\Column\RecordDocumentRow;
use Foresi\Shared\Domain\View\AttributeType;
use Foresi\Ui\Contract\Attribute;
use Foresi\Ui\Contract\DataSource;

/**
 * The columns of the documents of a record, those its tab always showed: the title, the type,
 * the status and when it was made.
 */
final readonly class RecordDocumentColumns implements DataSource
{
    public const string LIST = RecordDocumentLists::KEY;

    public function attributes(string $list): iterable
    {
        if (self::LIST !== $list) {
            return [];
        }
        $label = static fn (string $key): string => 'document_templates.column.'.$key;

        return [
            new Attribute('title', $label('title'), AttributeType::Text, static fn (RecordDocumentRow $row): string => $row->document->title(), defaultVisible: true, defaultPosition: 10, cell: static fn (RecordDocumentRow $row): string => $row->document->title(), locked: true, truncate: true),
            new Attribute('type', $label('type'), AttributeType::Text, static fn (RecordDocumentRow $row): string => $row->type, defaultVisible: true, defaultPosition: 20, cell: static fn (RecordDocumentRow $row): string => $row->type, phone: false),
            new Attribute('status', $label('status'), AttributeType::Text, static fn (RecordDocumentRow $row): string => $row->status['label'], defaultVisible: true, defaultPosition: 30, cell: static fn (RecordDocumentRow $row): array => ['badges' => [$row->status]]),
            new Attribute('created', $label('created'), AttributeType::Text, static fn (RecordDocumentRow $row): string => $row->created, defaultVisible: true, defaultPosition: 40, cell: static fn (RecordDocumentRow $row): string => $row->created, phone: false),
        ];
    }
}
