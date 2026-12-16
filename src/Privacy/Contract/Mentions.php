<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Privacy\Contract;

use Foresi\Shared\Contract\Privacy\DataSubject;
use Foresi\Shared\Contract\Privacy\PersonalData;

/**
 * How free text mentions a data subject (ADR 0058): by one of their names or
 * e-mail addresses, exactly as written, whatever the case.
 *
 * A source finds the mentions in a column of free text with a LIKE condition
 * on the lowercase column for each pattern, escaped with ESCAPE, such as
 * "LOWER(c.body) LIKE :mention0 ESCAPE '!'" in DQL, and checks a text it
 * already holds with matches(). Erasure replaces them with replace().
 */
final readonly class Mentions
{
    /** The escape character of the patterns. */
    public const string ESCAPE = '!';

    private function __construct()
    {
    }

    /**
     * The LIKE patterns of the subject's names and e-mail addresses, lowercase
     * and escaped, such as "%jana nováková%"; empty for a subject Foresi knows
     * no name or address of.
     *
     * @return list<string>
     */
    public static function patterns(DataSubject $subject): array
    {
        return array_map(
            static fn (string $term): string => '%'.strtr($term, [self::ESCAPE => self::ESCAPE.self::ESCAPE, '%' => self::ESCAPE.'%', '_' => self::ESCAPE.'_']).'%',
            self::terms($subject),
        );
    }

    /**
     * Whether the text mentions one of the subject's names or e-mail addresses.
     */
    public static function matches(DataSubject $subject, ?string $text): bool
    {
        if (null === $text || '' === $text) {
            return false;
        }
        $text = mb_strtolower($text);

        return array_any(self::terms($subject), fn (string $term): bool => str_contains($text, $term));
    }

    /**
     * The text with every mention of one of the subject's names or e-mail
     * addresses, whatever its case, replaced by PersonalData::ERASED; the
     * longest first, so an address that holds a name is replaced whole.
     *
     * @since module API 4.1
     */
    public static function replace(DataSubject $subject, ?string $text): ?string
    {
        if (null === $text || '' === $text) {
            return $text;
        }
        $terms = self::terms($subject);
        usort($terms, static fn (string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));
        foreach ($terms as $term) {
            $text = (string) preg_replace('/'.preg_quote($term, '/').'/iu', PersonalData::ERASED, $text);
        }

        return $text;
    }

    /**
     * A value of JSON with every mention replaced in each of its strings, keys
     * kept (replace()).
     *
     * @since module API 4.1
     */
    public static function replaceIn(DataSubject $subject, mixed $value): mixed
    {
        if (\is_string($value)) {
            return self::replace($subject, $value);
        }
        if (\is_array($value)) {
            return array_map(static fn (mixed $item): mixed => self::replaceIn($subject, $item), $value);
        }

        return $value;
    }

    /**
     * @return list<string>
     */
    private static function terms(DataSubject $subject): array
    {
        return array_values(array_unique(array_map(mb_strtolower(...), [...$subject->names, ...$subject->emailAddresses])));
    }
}
