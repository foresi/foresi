<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\DocumentTemplates\Integration\Ui\Column;

use Foresi\DocumentTemplates\Application\View\DocumentLists;
use Foresi\DocumentTemplates\Infrastructure\Column\RecordDocumentRow;
use Foresi\DocumentTemplates\Integration\Ui\Screen\DocumentScreen;
use Foresi\Shared\Domain\View\AttributeType;
use Foresi\Ui\Contract\Attribute;
use Foresi\Ui\Contract\DataSource;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The columns of the documents, those their list always showed: the title, the type, the status,
 * the records it belongs to and when it was made.
 */
final readonly class DocumentColumns implements DataSource
{
    public const string LIST = DocumentLists::KEY;

    public function __construct(private DocumentScreen $screen, private TranslatorInterface $translator)
    {
    }

    public function attributes(string $list): iterable
    {
        if (self::LIST !== $list) {
            return [];
        }
        $label = static fn (string $key): string => 'document_templates.column.'.$key;
        $links = fn (RecordDocumentRow $row): string => implode(', ', $this->screen->linkLabels($row->document));

        return [
            new Attribute('title', $label('title'), AttributeType::Text, static fn (RecordDocumentRow $row): string => $row->document->title(), defaultVisible: true, defaultPosition: 10, cell: static fn (RecordDocumentRow $row): string => $row->document->title(), locked: true, truncate: true),
            new Attribute('type', $label('type'), AttributeType::Text, static fn (RecordDocumentRow $row): string => $row->type, defaultVisible: true, defaultPosition: 20, cell: static fn (RecordDocumentRow $row): string => $row->type, phone: false),
            new Attribute('status', $label('status'), AttributeType::Text, static fn (RecordDocumentRow $row): string => $row->status['label'], defaultVisible: true, defaultPosition: 30, cell: static fn (RecordDocumentRow $row): array => ['badges' => [$row->status]]),
            new Attribute('links', $label('links'), AttributeType::Text, $links, defaultVisible: true, defaultPosition: 40, cell: fn (RecordDocumentRow $row): array|string => '' === ($text = $links($row)) ? ['empty' => $this->translator->trans('document_templates.none.links')] : $text, phone: false, wide: true, truncate: true),
            new Attribute('created', $label('created'), AttributeType::Text, static fn (RecordDocumentRow $row): string => $row->created, defaultVisible: true, defaultPosition: 50, cell: static fn (RecordDocumentRow $row): string => $row->created, phone: false),
        ];
    }
}
