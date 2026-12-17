<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Privacy\Domain;

/**
 * Where the export of a request's data stands: none yet (or it expired),
 * being generated in the background, ready to download, or failed.
 */
enum ExportState: string
{
    case None = 'none';
    case Generating = 'generating';
    case Ready = 'ready';
    case Failed = 'failed';
}
