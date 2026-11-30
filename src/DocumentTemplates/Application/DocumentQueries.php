<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\DocumentTemplates\Application;

use Foresi\DocumentTemplates\Domain\Document;
use Foresi\Shared\Application\View\ViewFilter;

/**
 * The documents a view of their list holds.
 */
interface DocumentQueries
{
    /**
     * The first documents the filter holds, newest first; those in the trash only when a condition
     * of the filter asks for them. A text narrows them to those whose title contains it, whatever
     * its case.
     *
     * @return list<Document>
     */
    public function index(ViewFilter $filter, string $text, int $limit): array;
}
