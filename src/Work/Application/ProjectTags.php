<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Work\Application;

use Foresi\Shared\Contract\Refused;

/**
 * Port: the firm's tags on projects (spec 36.18), answered by Work's Tags
 * integration, so it exists only where the Tags module is installed. Without it a
 * project carries no tags: no screen shows or picks them, the list has no tags field
 * or column, and a write that names tags is refused. Inject it nullable.
 *
 * A tag is {id, name, colour}, its colour a tone of Ui:Badge.
 */
interface ProjectTags
{
    /**
     * The tags of each project that carries some, by name, in one query; a tag in the
     * trash shows on none. Kept for on() until the end of the request.
     *
     * @param list<string> $projectIds
     *
     * @return array<string, list<array{id: string, name: string, colour: string}>> by project id
     */
    public function of(array $projectIds): array;

    /**
     * The tags of one project, as of() read them for the page, or read now.
     *
     * @return list<array{id: string, name: string, colour: string}>
     */
    public function on(string $projectId): array;

    /**
     * @return list<array{id: string, name: string, colour: string}> the firm's tags out of the trash, by name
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
     * Gives the project exactly these tags, each change in its history; its
     * work.project.updated names "tags".
     *
     * @param list<string> $tagIds
     *
     * @throws Refused
     */
    public function set(string $projectId, array $tagIds): void;

    /**
     * The tags of a project as a list's filter reads them: the correlated "<entity> <alias>
     * WHERE <correlation>" of its tags out of the trash, the project as $alias, and the
     * expression of such a tag's id in it.
     *
     * @return array{string, string}
     */
    public function filter(string $alias): array;

    /**
     * The ids of the tags the values name, each an id or a name whatever its case; none created.
     *
     * @param list<string> $values
     *
     * @return list<string>
     */
    public function matching(array $values): array;

    /**
     * What the project's page shows of its tags and, to whom may change them, its picker,
     * which comes back to $return.
     *
     * @return array<string, mixed> as @Tags/record_tags.html.twig takes it
     */
    public function panel(string $projectId, string $return): array;

    /**
     * The address of the picker of a filter by tags.
     */
    public function pickerUrl(): string;

    /**
     * The tag an entry of a project's history added or took away, by name.
     *
     * @param array<string, array<mixed>> $changes
     *
     * @return array{name: string, removed: bool}|null null for an entry that is no tag
     */
    public function historyChange(string $entityClass, array $changes): ?array;
}
