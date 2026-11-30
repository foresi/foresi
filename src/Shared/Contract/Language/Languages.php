<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Shared\Contract\Language;

/**
 * The languages this instance offers, a public service: Shared's English and
 * Czech, then those of the installed modules.
 */
interface Languages
{
    /**
     * @return list<Language>
     */
    public function all(): array;

    public function has(string $code): bool;

    /**
     * The language of the instance (the parameter foresi.default_language): of the pages
     * before signing in, and of a person whose own language is not known.
     */
    public function default(): Language;
}
