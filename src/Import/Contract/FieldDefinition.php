<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Import\Contract;

/** A field of an import target that a source column can be mapped to. */
final readonly class FieldDefinition
{
    /**
     * @param list<string>          $aliases      lower-case, diacritics-free header names that suggest this field
     * @param list<string>          $choices      the allowed values of a Choice field
     * @param array<string, string> $choiceNames  other names of the choices (translated ones), by folded name (see HeaderName::normalise), each naming one of the choices
     * @param array<string, string> $choiceLabels the label of each choice, a translation key or plain text, by choice (since module API 3.3); a choice without one is labelled import.value.<target>.<field>.<choice>, or by the choice itself
     */
    public function __construct(
        public string $key,
        public string $labelKey,
        public FieldType $type,
        public bool $required = false,
        public array $aliases = [],
        public array $choices = [],
        public string $group = '',
        public array $choiceNames = [],
        public array $choiceLabels = [],
    ) {
    }
}
