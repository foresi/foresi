<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Support\Privacy;

use Foresi\Shared\Contract\Privacy\PersonalDataExport;

/**
 * An export that keeps what a PersonalDataSource writes, for the tests of a
 * module's source.
 */
final class InMemoryPersonalDataExport implements PersonalDataExport
{
    /** @var array<string, array<string, array<string, mixed>>> by record kind, then id */
    public array $records = [];

    /** @var list<array{record: string, id: string, name: string, path: string}> */
    public array $files = [];

    public function record(string $record, string $id, array $values): void
    {
        $this->records[$record][$id] = $values;
    }

    public function file(string $record, string $id, string $name, string $path): void
    {
        $this->files[] = ['record' => $record, 'id' => $id, 'name' => $name, 'path' => $path];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function valuesOf(string $record, string $id): ?array
    {
        return $this->records[$record][$id] ?? null;
    }
}
