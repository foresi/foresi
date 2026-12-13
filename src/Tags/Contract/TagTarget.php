<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tags\Contract;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * The records of some kinds that carry tags (since module API 3.18). The module
 * that owns them implements this in Integration/Tags/ and lists "tags" among its
 * optional modules, so it works without Tags. The record's module decides who
 * sees and changes its tags; Tags keeps the links and the one list of the firm.
 */
#[AutoconfigureTag(self::TAG)]
interface TagTarget
{
    public const string TAG = 'foresi.tags.target';

    /**
     * @return list<string> the record kinds this target answers for, snake case, such as ["task"]
     */
    public function kinds(): array;

    /** What records of the kind are called, plural, as a translation key or plain text, such as "Tasks". */
    public function kindLabel(string $kind): string;

    /** Whether the record exists and the person may see it, and so its tags. */
    public function canSee(string $kind, string $id): bool;

    /** Whether the person may change the record's tags; a guest too where the record allows it. */
    public function canTag(string $kind, string $id): bool;

    /** The name to show for the record, or null when it is gone. */
    public function label(string $kind, string $id): ?string;

    /** The screen of the record, or null when it is gone. */
    public function url(string $kind, string $id): ?string;

    /**
     * The audited record whose history shows a tag added to or removed from this
     * one, such as the task itself; null keeps those changes out of any record's history.
     */
    public function auditRoot(string $kind, string $id): ?TagAuditRoot;

    /**
     * Told in the unit of work that changed the record's tags (a set or a merge),
     * so the record's module records its own "updated" event with the field "tags".
     */
    public function tagsChanged(string $kind, string $id): void;
}
