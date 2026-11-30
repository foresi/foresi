<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Shared\Application;

/**
 * How a reference to a record is stored in Markdown: "[text](kind:UUID)", a
 * link of its own scheme beside the mention's. The text is what the person
 * selected, unchanged but for a backslash before "[", "]" and "\"; the kind and
 * the id say which record it means. A kind belongs to the module that writes
 * it, and only the page that knows the kind shows more than the text.
 */
final class RecordReferenceSyntax
{
    public const int MAX_TEXT = 500;

    /** The pattern without delimiters: the text, escaped, the kind, then the id. */
    public const string PATTERN = '\[((?:\\\\[\[\]\\\\]|[^\[\]\\\\\r\n]){1,500})\]\(([a-z][a-z0-9_]{0,39}):([0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12})\)';

    private function __construct()
    {
    }

    /**
     * The token for a record of the kind with this text: line breaks become spaces, and "[", "]" and "\" are escaped.
     */
    public static function token(string $text, string $kind, string $id): string
    {
        $text = trim((string) preg_replace('/[\r\n]+/', ' ', $text));

        return '['.addcslashes($text, '[]\\').']('.$kind.':'.strtolower($id).')';
    }

    /**
     * The text of a token as the person wrote it, the escapes taken away.
     */
    public static function text(string $escaped): string
    {
        return (string) preg_replace('/\\\\([\[\]\\\\])/', '$1', $escaped);
    }

    /**
     * The records of the kind the source refers to, each once, in the order of their first reference.
     *
     * @return list<string>
     */
    public static function ids(string $source, string $kind): array
    {
        preg_match_all('/'.self::PATTERN.'/u', $source, $matches, \PREG_SET_ORDER);
        $matches = array_filter($matches, static fn (array $match): bool => $kind === $match[2]);

        return array_values(array_unique(array_map(static fn (array $match): string => strtolower($match[3]), $matches)));
    }
}
