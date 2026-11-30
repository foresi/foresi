<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Support;

use Foresi\Shared\Contract\Field\FieldDefinition;
use Foresi\Shared\Contract\Field\Fields;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * The custom fields the installed modules add to a record. A test of a record reads
 * them instead of a list, because nobody knows which modules are installed.
 */
final class InstalledFields
{
    /**
     * The custom_fields of a record without a value in an API payload.
     *
     * @return array<string, null>
     */
    public static function unset(ContainerInterface $container, string $record): array
    {
        return array_fill_keys(self::keys($container, $record), null);
    }

    /**
     * @return list<string>
     */
    public static function keys(ContainerInterface $container, string $record): array
    {
        $fields = $container->get(Fields::class); // @phpstan-ignore symfonyContainer.privateService (the test container of a KernelTestCase holds the private services)

        return array_map(static fn (FieldDefinition $field): string => $field->key, $fields->definitions($record));
    }

    /**
     * Only the test-only fields of LentFields, without the ones of installed modules.
     *
     * @template T
     *
     * @param array<T> $values by field key
     *
     * @return array<T>
     */
    public static function lent(array $values): array
    {
        return array_filter($values, static fn (int|string $key): bool => str_starts_with((string) $key, 'test_fields_'), \ARRAY_FILTER_USE_KEY);
    }
}
