<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Work\Application;

use Foresi\Shared\Contract\Refused;

/**
 * Port: the firm's tags on tasks (spec 36.18), answered by Work's Tags
 * integration, so it exists only where the Tags module is installed. Without it
 * a task carries no tags: no screen shows or picks them, the lists have no tags
 * field or column, and a write that names tags is refused. Inject it nullable.
 */
interface TaskTags
{
    /**
     * The tags of each task that carries some, by name, in one query; a tag in the trash shows on none.
     *
     * @param list<string> $taskIds
     *
     * @return array<string, list<TaskTag>> by task id
     */
    public function of(array $taskIds): array;

    /**
     * @return list<TaskTag> the firm's tags out of the trash, by name, as the pickers offer them
     */
    public function all(): array;

    /**
     * The ids after a write of the tags by ids, by names, or by adding and removing names or
     * ids (spec 36.18, D6); a name of no tag is created when the person may create tags.
     *
     * @param list<string>      $current the ids carried now
     * @param list<string>|null $ids
     * @param list<string>|null $names
     * @param list<string>      $add
     * @param list<string>      $remove
     *
     * @return list<string>
     *
     * @throws Refused
     */
    public function changed(array $current, ?array $ids, ?array $names, array $add, array $remove): array;

    /**
     * Gives the task exactly these tags, each change in its history; the task is marked
     * changed and its "updated" event names the field "tags".
     *
     * @param list<string> $tagIds
     *
     * @throws Refused
     */
    public function set(string $taskId, array $tagIds): void;

    /**
     * The tags of a task as a list's filter reads them: the correlated "<entity> <alias> WHERE
     * <correlation>" of its tags out of the trash, the task as $alias, and the expression of
     * such a tag's id in it.
     *
     * @return array{string, string}
     */
    public function filter(string $alias): array;
}
