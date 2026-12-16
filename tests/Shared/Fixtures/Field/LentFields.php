<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Shared\Fixtures\Field;

use Foresi\Shared\Contract\Field\FieldDefinition;
use Foresi\Shared\Contract\Field\FieldExpression;
use Foresi\Shared\Contract\Field\Fields;
use Foresi\Shared\Contract\Field\FieldSource;
use Foresi\Shared\Infrastructure\Field\DoctrineFieldSource;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * A field source of the test environment only: the test-only custom fields lent to a
 * record kind of the application, such as the contacts, by a test, for its container.
 * The values stay in the test-only table, keyed by the record's id, so the record's
 * lists read, filter, sort and search them as they would an extension of its own.
 * Nothing is lent until a test lends it.
 */
final class LentFields implements FieldSource
{
    private ?string $record = null;

    /** @var list<string> */
    private array $required = [];

    /** @var list<string> */
    private array $offApi = [];

    /** @var list<string> */
    private array $offTemplate = [];

    /** @var list<string> */
    private array $offImport = [];

    public function __construct(private readonly DoctrineFieldSource $fields)
    {
    }

    /**
     * Lends the fields to the record kind in this container, before its lists are read.
     *
     * @param list<string> $required    the keys of the fields that are required there, such as "test_fields_code"
     * @param list<string> $offApi      the keys of the fields left out of the REST API and MCP there (api: false)
     * @param list<string> $offTemplate the keys of the fields left out of the document templates there (template: false)
     * @param list<string> $offImport   the keys of the fields left out of the import and export there (import: false)
     */
    public static function lend(ContainerInterface $container, string $record, array $required = [], array $offApi = [], array $offTemplate = [], array $offImport = []): Fields
    {
        $lent = $container->get(self::class); // @phpstan-ignore symfonyContainer.serviceNotFound (registered in the test environment only, and PHPStan reads the dev container)
        \assert($lent instanceof self);
        $lent->record = $record;
        $lent->required = $required;
        $lent->offApi = $offApi;
        $lent->offTemplate = $offTemplate;
        $lent->offImport = $offImport;

        return $container->get(Fields::class); // @phpstan-ignore symfonyContainer.privateService (the test container of a KernelTestCase holds the private services)
    }

    public function definitions(string $record): array
    {
        if (null === $this->record || $record !== $this->record) {
            return [];
        }

        return array_map(fn (FieldDefinition $field): FieldDefinition => new FieldDefinition(
            $field->key, $record, $field->kind, $field->label, $field->options, $field->module,
            $field->filterable, $field->sortable, $field->required || \in_array($field->key, $this->required, true), $field->guests, $field->api && !\in_array($field->key, $this->offApi, true), $field->template && !\in_array($field->key, $this->offTemplate, true), $field->import && !\in_array($field->key, $this->offImport, true), $field->searchable, $field->currency, $field->privacy,
        ), $this->fields->definitions(FixtureNoteExtension::RECORD));
    }

    public function read(string $record, array $ids): array
    {
        return $record === $this->record ? $this->fields->read(FixtureNoteExtension::RECORD, $ids) : [];
    }

    public function write(string $record, string $id, array $values): void
    {
        $this->fields->write(FixtureNoteExtension::RECORD, $id, $values);
    }

    public function expression(string $record, string $key, string $root): FieldExpression
    {
        return $this->fields->expression(FixtureNoteExtension::RECORD, $key, $root);
    }
}
