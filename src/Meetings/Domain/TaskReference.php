<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Meetings\Domain;

use Foresi\Shared\Application\RecordReferenceSyntax;

/**
 * A reference to a task of Work in the minutes: "[text](task:UUID)".
 */
final class TaskReference
{
    /** The kind of the records in {@see RecordReferenceSyntax}; the Markdown editor writes it too. */
    public const string KIND = 'task';

    private function __construct()
    {
    }

    public static function token(string $text, string $taskId): string
    {
        return RecordReferenceSyntax::token($text, self::KIND, $taskId);
    }

    /**
     * @return list<string>
     */
    public static function ids(string $minutes): array
    {
        return RecordReferenceSyntax::ids($minutes, self::KIND);
    }
}
