<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Audit\Application;

use Foresi\Audit\Domain\AuditEntry;

/**
 * The entries of a log as the steps a person took: the commands of a module may
 * save one action under one correlation, which makes a step of it.
 */
final class AuditSteps
{
    /**
     * Consecutive entries of one correlation make one step; an entry without one is a step of its own.
     *
     * @param list<AuditEntry> $entries
     *
     * @return list<non-empty-list<AuditEntry>>
     */
    public static function of(array $entries): array
    {
        return self::grouped($entries, static fn (): bool => false);
    }

    /**
     * The same for a module whose commands set no correlation: entries without one are one
     * step too when the same person made them within the same second, each of another entity,
     * as a save of a record and its custom fields does. A second change of the same entity is
     * a step of its own.
     *
     * @param list<AuditEntry> $entries
     *
     * @return list<non-empty-list<AuditEntry>>
     */
    public static function ofSaves(array $entries): array
    {
        return self::grouped($entries, self::sameSave(...));
    }

    /**
     * @param list<AuditEntry>                                       $entries
     * @param \Closure(non-empty-list<AuditEntry>, AuditEntry): bool $together whether an entry without a correlation belongs to the group before it
     *
     * @return list<non-empty-list<AuditEntry>>
     */
    private static function grouped(array $entries, \Closure $together): array
    {
        $groups = [];
        $previous = null;
        foreach ($entries as $entry) {
            $key = $entry->correlationId();
            $last = array_key_last($groups);
            if (null !== $last && $key === $previous && (null !== $key || $together($groups[$last], $entry))) {
                $groups[$last][] = $entry;
            } else {
                $groups[] = [$entry];
            }
            $previous = $key;
        }

        return $groups;
    }

    /**
     * @param non-empty-list<AuditEntry> $group
     */
    private static function sameSave(array $group, AuditEntry $entry): bool
    {
        return $group[0]->userId() === $entry->userId()
            && $group[0]->occurredAt()->getTimestamp() === $entry->occurredAt()->getTimestamp()
            && array_all($group, static fn (AuditEntry $other): bool => [$other->entityClass(), $other->entityId()] !== [$entry->entityClass(), $entry->entityId()]);
    }
}
