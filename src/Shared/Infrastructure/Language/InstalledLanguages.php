<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Shared\Infrastructure\Language;

use Foresi\Shared\Contract\Language\Language;
use Foresi\Shared\Contract\Language\Languages;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * The languages LanguagesPass collected when the container was built.
 */
#[Exclude]
final readonly class InstalledLanguages implements Languages
{
    /** @var non-empty-array<string, Language> by code */
    private array $languages;

    /**
     * @param array<string, string> $names   the native name by code
     * @param string                $default one of the codes
     */
    public function __construct(array $names, private string $default)
    {
        $languages = [];
        foreach ($names as $code => $name) {
            $languages[$code] = new Language($code, $name);
        }
        if (!isset($languages[$default])) {
            throw new \InvalidArgumentException(\sprintf('The default language "%s" is not offered.', $default));
        }
        $this->languages = $languages;
    }

    public function all(): array
    {
        return array_values($this->languages);
    }

    public function has(string $code): bool
    {
        return isset($this->languages[$code]);
    }

    public function default(): Language
    {
        return $this->languages[$this->default];
    }
}
