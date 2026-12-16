<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Privacy\Application\Export;

/**
 * Where the exports are kept, each a ZIP of its own: written whole or not at
 * all, so a failure never leaves half a file.
 */
interface ExportStore
{
    /**
     * Writes the ZIP: data.json, README.html and the readable files.
     *
     * @param array<string, mixed> $data
     * @param list<ExportedFile>   $files
     *
     * @return string the key it is kept under
     */
    public function write(string $requestId, array $data, string $readme, array $files): string;

    /**
     * @return string|null the local path of the ZIP, null when it is gone
     */
    public function path(string $key): ?string;

    public function delete(string $key): void;
}
