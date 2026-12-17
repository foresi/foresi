<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Work\Application\Api;

use Foresi\Shared\Application\Field\CustomFieldsOf;
use Foresi\Shared\Contract\Operation\Field;
use Foresi\Shared\Contract\Operation\Omitted;
use Foresi\Shared\Contract\Operation\Operation;
use Foresi\Work\Contract\Field\TaskExtension;
use Foresi\Work\Domain\Task;

/**
 * A partial change of a task over the API and MCP (ADR 0032): a field left out
 * keeps its value, an optional field sent as null is cleared. Each field goes
 * through the use case the task page saves it with, in the order of the fields.
 */
#[Operation(
    name: 'tasks.update',
    method: 'PATCH',
    path: '/api/v1/tasks/{taskId}',
    tool: 'foresi_update_task',
    scope: 'tasks:write',
    title: 'Update a task',
    description: 'Changes the fields given of a task and keeps the rest; responsible_id, due_on, section_id and estimate_minutes sent as null are cleared. '
        .'To complete a task, set status_id to a status of type done or closed of its project (foresi_get_project lists them); to reopen it, to one of type open. '
        .'tag_ids (by id) or tags (by name, a name of no tag creating it) replaces the tags of the task; add_tags and remove_tags, each names or ids, change only those, and go with neither of the two. A guest only names tags that exist. estimate_minutes is the time the task should take, which counts towards capacity: only the people of the organisation who may log time on the task change it (not_allowed), 1 to '.Task::MAX_ESTIMATE_MINUTES.' minutes (estimate). A new responsible is told and follows the task; the watchers hear of a new status. Each field changed records its own change.',
    response: 'TaskDetail',
)]
final readonly class UpdateTaskInput
{
    /**
     * @param list<string>|Omitted         $tagIds
     * @param list<string>|Omitted         $tags
     * @param list<string>|Omitted         $addTags
     * @param list<string>|Omitted         $removeTags
     * @param array<string, mixed>|Omitted $customFields
     */
    public function __construct(
        #[Field('The id of the task.', format: 'uuid')]
        public string $taskId,
        #[Field('What is to be done.', maxLength: Task::MAX_TITLE_LENGTH)]
        public string|Omitted $title = new Omitted(),
        #[Field('More about it, in Markdown; an empty text clears it.')]
        public string|Omitted $description = new Omitted(),
        #[Field('A status of the project of the task.', format: 'uuid')]
        public string|Omitted $statusId = new Omitted(),
        #[Field('The person responsible, their id as foresi_list_project_people gives it; null for nobody.', format: 'uuid')]
        public string|Omitted|null $responsibleId = new Omitted(),
        #[Field('The day it is due, YYYY-MM-DD; null for none.', format: 'date')]
        public string|Omitted|null $dueOn = new Omitted(),
        #[Field('How urgent it is.', enum: ['none', 'low', 'medium', 'high', 'urgent'])]
        public string|Omitted $priority = new Omitted(),
        #[Field('A section of its project; null for none.', format: 'uuid')]
        public string|Omitted|null $sectionId = new Omitted(),
        #[Field('The time the task should take, in whole minutes, 1 to '.Task::MAX_ESTIMATE_MINUTES.' (9,999 hours); 480 is 8 hours. null clears it.')]
        public int|Omitted|null $estimateMinutes = new Omitted(),
        #[Field('The tags of the task, by id as foresi_list_tags gives them; replaces those it has.', items: 'string')]
        public array|Omitted $tagIds = new Omitted(),
        #[Field('The tags of the task, by name whatever its case; replaces those it has, a name of no tag creating it.', items: 'string')]
        public array|Omitted $tags = new Omitted(),
        #[Field('Tags to add, each a name or an id; a name of no tag creates it. Keeps the others.', items: 'string')]
        public array|Omitted $addTags = new Omitted(),
        #[Field('Tags to take away, each a name or an id; one the task does not carry changes nothing.', items: 'string')]
        public array|Omitted $removeTags = new Omitted(),
        #[Field('The custom fields to change, by key, as foresi_list_fields lists them for tasks; null clears one, a field left out keeps its value.', items: Field::ONE_OBJECT)]
        #[CustomFieldsOf(TaskExtension::RECORD)]
        public array|Omitted $customFields = new Omitted(),
    ) {
    }
}
