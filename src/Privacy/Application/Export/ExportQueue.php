<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Privacy\Application\Export;

/**
 * Asks the background worker to generate the export of a request.
 */
interface ExportQueue
{
    public function queue(GenerateExport $message): void;
}
