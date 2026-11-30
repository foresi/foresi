<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Import\Infrastructure\Column;

use Foresi\Import\Application\Target\TargetRegistry;
use Foresi\Import\Application\View\ImportPreviewLists;
use Foresi\Import\Domain\Import;
use Foresi\Import\Domain\ImportRow;
use Foresi\Shared\Domain\View\AttributeType;
use Foresi\Ui\Contract\Attribute;
use Foresi\Ui\Contract\DataSource;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The columns of the rows of a checked import: the row number, and the fields of the import's
 * target its file fills, each as the file states it. A field is a column of its own whatever
 * column of a file it is read from, so a person's columns hold from one file to the next. The
 * first few of the file show by default, as the preview always showed them.
 */
final readonly class ImportPreviewColumns implements DataSource
{
    public const string LIST = ImportPreviewLists::KEY;
    /** The fields shown by default besides the row number. */
    private const int SHOWN = 4;

    public function __construct(private TargetRegistry $targets, private TranslatorInterface $translator)
    {
    }

    public function attributes(string $list): iterable
    {
        if (self::LIST !== $list) {
            return [];
        }
        $attributes = [new Attribute('row', 'import.check.column_row', AttributeType::Number, static fn (ImportRow $row): int => $row->rowNumber(), defaultVisible: true, defaultPosition: 10, cell: fn (ImportRow $row): string => $this->translator->trans('import.number', ['value' => $row->rowNumber()]), locked: true)];
        foreach ($this->targets->all() as $target) {
            foreach ($target->fields() as $field) {
                $key = $this->key($target->key(), $field->key);
                $cell = static function (ImportRow $row, array $context) use ($key): string {
                    $column = self::columns($context)[$key] ?? null;

                    return null === $column ? '' : trim($row->raw()[$column] ?? '');
                };
                $attributes[] = new Attribute($key, $field->labelKey, AttributeType::Text, $cell, defaultVisible: true, defaultPosition: 10 + 10 * \count($attributes), cell: $cell,
                    available: static fn (array $context): bool => isset(self::columns($context)[$key]),
                    default: static fn (array $context): bool => \in_array($key, \array_slice(array_keys(self::columns($context)), 0, self::SHOWN), true),
                );
            }
        }

        return $attributes;
    }

    /**
     * The context of an import's list: the column of the file each field is read from, by the
     * field's key in the list, in the order of the file.
     *
     * @return array{columns: array<string, int>}
     */
    public function context(Import $import): array
    {
        $fields = [];
        foreach ($this->targets->get($import->targetKey())->fields() as $field) {
            $fields[$field->key] = true;
        }
        $columns = [];
        foreach ($import->mapping()->columns as $column => $field) {
            if (null !== $field && isset($fields[$field])) {
                $columns[$this->key($import->targetKey(), $field)] = $column;
            }
        }

        return ['columns' => $columns];
    }

    private function key(string $target, string $field): string
    {
        $snake = static fn (string $name): string => trim((string) preg_replace('/[^a-z0-9]+/', '_', strtolower((string) preg_replace('/(?<=[a-z0-9])([A-Z])/', '_$1', $name))), '_');

        return $snake($target).'.'.$snake($field);
    }

    /**
     * @param array<array-key, mixed> $context
     *
     * @return array<string, int>
     */
    private static function columns(array $context): array
    {
        /** @var array<string, int> $columns */
        $columns = \is_array($context['columns'] ?? null) ? $context['columns'] : [];

        return $columns;
    }
}
