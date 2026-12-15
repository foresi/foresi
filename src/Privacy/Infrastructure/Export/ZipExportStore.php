<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Privacy\Infrastructure\Export;

use Foresi\Privacy\Application\Export\ExportStore;
use Foresi\Shared\Domain\Id;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The exports as ZIP files below the share directory, one folder per request:
 * <request id>/<random id>.zip. A ZIP is written under a temporary name and
 * renamed when it is whole, so a failure never leaves half a file.
 */
final readonly class ZipExportStore implements ExportStore
{
    private const string KEY = '/^[0-9a-f-]{36}\/[0-9a-f-]{36}\.zip$/';

    public function __construct(
        #[Autowire(param: 'app.privacy_exports_dir')]
        private string $root,
    ) {
    }

    public function write(string $requestId, array $data, string $readme, array $files): string
    {
        $key = $requestId.'/'.Id::generate().'.zip';
        if (1 !== preg_match(self::KEY, $key)) {
            throw new \InvalidArgumentException('An export is kept under the id of its request.');
        }
        $target = $this->root.'/'.$key;
        $folder = \dirname($target);
        if (!is_dir($folder) && !mkdir($folder, 0o770, true) && !is_dir($folder)) {
            throw new \RuntimeException('The folder of the exports cannot be created.');
        }
        $partial = $target.'.part';
        $zip = new \ZipArchive();
        try {
            if (true !== $zip->open($partial, \ZipArchive::CREATE | \ZipArchive::OVERWRITE)) {
                throw new \RuntimeException('The export cannot be written.');
            }
            $zip->addFromString('data.json', json_encode($data, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_PRESERVE_ZERO_FRACTION | \JSON_THROW_ON_ERROR));
            $zip->addFromString('README.html', $readme);
            foreach ($files as $file) {
                if (!$zip->addFile($file->source, $file->entry)) {
                    throw new \RuntimeException('A file of the export cannot be added.');
                }
            }
            if (!$zip->close()) {
                throw new \RuntimeException('The export cannot be written.');
            }
            if (!rename($partial, $target)) {
                throw new \RuntimeException('The export cannot be stored.');
            }
        } catch (\Throwable $failure) {
            if (is_file($partial)) {
                unlink($partial);
            }
            throw $failure;
        }

        return $key;
    }

    public function path(string $key): ?string
    {
        if (1 !== preg_match(self::KEY, $key)) {
            return null;
        }
        $path = $this->root.'/'.$key;

        return is_file($path) ? $path : null;
    }

    public function delete(string $key): void
    {
        $path = $this->path($key);
        if (null === $path) {
            return;
        }
        unlink($path);
        $folder = \dirname($path);
        if ([] === array_diff(false === ($entries = scandir($folder)) ? [] : $entries, ['.', '..'])) {
            rmdir($folder);
        }
    }
}
