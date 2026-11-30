<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Audit\Application;

/**
 * One step of a record's history: who took it and when, what happened to the
 * record as a whole, and which of its fields changed.
 */
final readonly class HistoryStep
{
    public const string CREATED = 'created';

    /**
     * @param string|null  $userId null for the application's own work
     * @param string|null  $event  CREATED or a key the record's module gives, such as "archived"; null when only fields changed
     * @param list<string> $fields the translation keys of the labels of the fields that changed, custom fields included
     */
    public function __construct(
        public \DateTimeImmutable $at,
        public ?string $userId,
        public ?string $event,
        public array $fields,
    ) {
    }
}
