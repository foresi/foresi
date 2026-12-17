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
use Foresi\Work\Domain\Priority;
use Foresi\Work\Domain\Task;

/**
 * A new task over the API and MCP (ADR 0032), as the project page adds one.
 */
#[Operation(
    name: 'tasks.create',
    method: 'POST',
    path: '/api/v1/tasks',
    tool: 'foresi_create_task',
    scope: 'tasks:write',
    title: 'Create a task',
    description: 'Adds a task at the end of a project the person sees; with parent_id it is a subtask of a task of the same project that is not a subtask itself. '
        .'Without status_id it starts in the first open status of the project; foresi_get_project lists the statuses and sections. '
        .'The responsible must see the task: find them with foresi_list_project_people. Whoever creates the task and its responsible follow it, and the responsible is told. '
        .'Give its tags by id (tag_ids, as foresi_list_tags lists them) or by name (tags), a name of no tag creating it; a guest only names tags that exist. '
        .'estimate_minutes sets the time the task should take, which counts towards capacity; only the people of the organisation who may log time on the task set it (not_allowed), and it is 1 to '.Task::MAX_ESTIMATE_MINUTES.' minutes (estimate). '
        .'An archived project takes no tasks (archived).',
    status: 201,
    response: 'TaskDetail',
)]
final readonly class CreateTaskInput
{
    /**
     * @param list<string>|Omitted         $tagIds
     * @param list<string>|Omitted         $tags
     * @param array<string, mixed>|Omitted $customFields
     */
    public function __construct(
        #[Field('The project of the task.', format: 'uuid')]
        public string $projectId,
        #[Field('What is to be done.', maxLength: Task::MAX_TITLE_LENGTH)]
        public string $title,
        #[Field('More about it, in Markdown.')]
        public string $description = '',
        #[Field('A section of the project; none when left out.', format: 'uuid')]
        public ?string $sectionId = null,
        #[Field('The task this is a subtask of.', format: 'uuid')]
        public ?string $parentId = null,
        #[Field('A status of the project; its first open one when left out.', format: 'uuid')]
        public ?string $statusId = null,
        #[Field('The person responsible, their id as foresi_list_project_people gives it; nobody when left out.', format: 'uuid')]
        public ?string $responsibleId = null,
        #[Field('The day it is due, YYYY-MM-DD.', format: 'date')]
        public ?string $dueOn = null,
        #[Field('How urgent it is.', enum: ['none', 'low', 'medium', 'high', 'urgent'])]
        public string $priority = Priority::None->value,
        #[Field('The time the task should take, in whole minutes, 1 to '.Task::MAX_ESTIMATE_MINUTES.' (9,999 hours); 480 is 8 hours. None when left out.')]
        public ?int $estimateMinutes = null,
        #[Field('The tags of the task, by id as foresi_list_tags gives them; not with tags.', items: 'string')]
        public array|Omitted $tagIds = new Omitted(),
        #[Field('The tags of the task, by name whatever its case; a name of no tag creates it. Not with tag_ids.', items: 'string')]
        public array|Omitted $tags = new Omitted(),
        #[Field('The custom fields by key, as foresi_list_fields lists them for tasks; required ones need a value.', items: Field::ONE_OBJECT)]
        #[CustomFieldsOf(TaskExtension::RECORD)]
        public array|Omitted $customFields = new Omitted(),
    ) {
    }
}
