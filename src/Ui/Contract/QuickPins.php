<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Ui\Contract;

use Foresi\Shared\Application\View\ListDefinition;

/**
 * The quick filters of a list that keeps no saved views, such as the board or the week of time:
 * the page pins its own by default, and its Settings sheet pins others in the address, as
 * pins=<names in order> (empty for none), as WorkingDisplay reads them for a list with views.
 * Nothing is stored; a link keeps them.
 *
 * Since module API 4.0.
 */
final readonly class QuickPins
{
    /**
     * @param list<string>                                          $pinned   the names pinned, in order
     * @param list<array{key: string, label: string, pinned: bool}> $pinnable what the Settings sheet offers, those pinned first
     * @param array<string, string>                                 $query    pins, only when it differs from the page's own
     */
    private function __construct(public array $pinned, public array $pinnable, public bool $modified, public array $query)
    {
    }

    /**
     * @param array<array-key, mixed> $query   the page's query
     * @param array<string, string>   $fields  the label of each filter one can pin, by name, in order
     * @param list<string>            $default the names the page pins by default
     */
    public static function read(array $query, array $fields, array $default): self
    {
        $names = array_keys($fields);
        $own = self::names($default, $names) ?? [];
        $pinned = \array_key_exists(WorkingDisplay::PINNED, $query) ? (self::names($query[WorkingDisplay::PINNED], $names) ?? []) : $own;
        $pinnable = [];
        foreach ($pinned as $name) {
            $pinnable[$name] = ['key' => $name, 'label' => $fields[$name], 'pinned' => true];
        }
        foreach ($fields as $name => $label) {
            $pinnable[$name] ??= ['key' => $name, 'label' => $label, 'pinned' => false];
        }
        $modified = $pinned !== $own;

        return new self($pinned, array_values($pinnable), $modified, $modified ? [WorkingDisplay::PINNED => implode(',', $pinned)] : []);
    }

    /**
     * The quick filters a value names: a comma separated string (or a list, as a form without
     * JavaScript sends it), each a field the list can pin, once and at most MAX_PINNED; null when
     * it names none at all.
     *
     * @param list<string> $fields
     *
     * @return list<string>|null
     */
    public static function names(mixed $value, array $fields): ?array
    {
        if (\is_string($value)) {
            $value = '' === $value ? [] : explode(',', $value);
        }
        if (!\is_array($value)) {
            return null;
        }
        $keys = [];
        foreach ($value as $key) {
            $key = \is_string($key) ? trim($key) : '';
            if (\in_array($key, $fields, true) && !\in_array($key, $keys, true)) {
                $keys[] = $key;
            }
        }

        return \array_slice($keys, 0, WorkingDisplay::MAX_PINNED);
    }

    /**
     * What WorkingDisplay takes of a list's quick filters: the fields one can pin and those the
     * list pins by default.
     *
     * @return array{fields: list<string>, default: list<string>}
     */
    public static function ofList(ListDefinition $list): array
    {
        return ['fields' => array_keys($list->fields), 'default' => $list->pinned];
    }
}
