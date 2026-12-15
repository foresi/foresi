<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Privacy\Application\Export;

use Foresi\Shared\Contract\Privacy\PersonalDataExport;

/**
 * What the sources write for one export, under the module being asked: the
 * values of each record and its files, each file under the path it takes in
 * the ZIP, files/<module>/<record>/<id>/<name>.
 */
final class CollectedExport implements PersonalDataExport
{
    /** @var array<string, array<string, array<string, array<string, mixed>>>> by module, record kind and id */
    private array $records = [];

    /** @var list<ExportedFile> */
    private array $files = [];

    /** @var array<string, true> the paths taken in the ZIP */
    private array $paths = [];

    private ?string $module = null;

    public function forModule(string $module): void
    {
        $this->module = $module;
    }

    public function record(string $record, string $id, array $values): void
    {
        $this->records[$this->module()][$record][$id] = $values;
    }

    public function file(string $record, string $id, string $name, string $path): void
    {
        $module = $this->module();
        $folder = 'files/'.$this->segment($module).'/'.$this->segment($record).'/'.$this->segment($id).'/';
        $name = $this->segment($name);
        $entry = $folder.$name;
        for ($copy = 2; isset($this->paths[$entry]); ++$copy) {
            $dot = strrpos($name, '.');
            $entry = $folder.(false === $dot || 0 === $dot ? $name.' ('.$copy.')' : substr($name, 0, $dot).' ('.$copy.')'.substr($name, $dot));
        }
        $this->paths[$entry] = true;
        $this->files[] = new ExportedFile($module, $record, $id, $name, $entry, $path, is_file($path) && is_readable($path));
    }

    /**
     * @return array<string, array<string, array<string, array<string, mixed>>>> by module, record kind and id, each sorted
     */
    public function records(): array
    {
        $records = $this->records;
        ksort($records);
        foreach ($records as &$kinds) {
            ksort($kinds);
        }

        return $records;
    }

    /**
     * @return list<ExportedFile>
     */
    public function files(): array
    {
        return $this->files;
    }

    /**
     * @return list<string> every record id written
     */
    public function ids(): array
    {
        $ids = [];
        foreach ($this->records as $kinds) {
            foreach ($kinds as $byId) {
                foreach (array_keys($byId) as $id) {
                    $ids[] = (string) $id;
                }
            }
        }

        return array_values(array_unique($ids));
    }

    private function module(): string
    {
        return $this->module ?? throw new \LogicException('The export is written for a module: call forModule() first.');
    }

    /**
     * One segment of a path in the ZIP: no separators, no control characters, never empty or a dot.
     */
    private function segment(string $value): string
    {
        $value = trim((string) preg_replace('/[\x00-\x1F\x7F\/\\\\:*?"<>|]+/u', '_', $value));

        return '' === trim($value, '.') ? '_' : $value;
    }
}
