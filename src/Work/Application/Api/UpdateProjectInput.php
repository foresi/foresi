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
use Foresi\Work\Contract\Field\ProjectExtension;
use Foresi\Work\Domain\Project;

/**
 * A partial change of a project over the API and MCP (ADR 0032): a field left
 * out keeps its value; the client sent as null is cleared.
 */
#[Operation(
    name: 'projects.update',
    method: 'PATCH',
    path: '/api/v1/projects/{projectId}',
    tool: 'foresi_update_project',
    scope: 'projects:write',
    title: 'Update a project',
    description: 'Changes the name, client or description of a project and keeps the rest; client_id sent as null leaves the project without a client. tag_ids (by id) or tags (by name, a name of no tag creating it) replaces its tags; add_tags and remove_tags, each names or ids, change only those, and go with neither of the two. Only the owners and team members may (forbidden).',
    response: 'ProjectDetail',
)]
final readonly class UpdateProjectInput
{
    /**
     * @param array<string, mixed>|Omitted $customFields
     * @param list<string>|Omitted         $tagIds
     * @param list<string>|Omitted         $tags
     * @param list<string>|Omitted         $addTags
     * @param list<string>|Omitted         $removeTags
     */
    public function __construct(
        #[Field('The id of the project.', format: 'uuid')]
        public string $projectId,
        #[Field('The name of the project.', maxLength: Project::MAX_NAME_LENGTH)]
        public string|Omitted $name = new Omitted(),
        #[Field('The client, a contact as foresi_search_contacts returns it; null for none.', format: 'uuid')]
        public string|Omitted|null $clientId = new Omitted(),
        #[Field('What it is about, in Markdown; an empty text clears it.')]
        public string|Omitted $description = new Omitted(),
        #[Field('The custom fields to change, by key, as foresi_list_fields lists them for projects; null clears one, a field left out keeps its value.', items: Field::ONE_OBJECT)]
        #[CustomFieldsOf(ProjectExtension::RECORD)]
        public array|Omitted $customFields = new Omitted(),
        #[Field('The tags of the project, by id as foresi_list_tags gives them; replaces those it has.', items: 'string')]
        public array|Omitted $tagIds = new Omitted(),
        #[Field('The tags of the project, by name whatever its case; replaces those it has, a name of no tag creating it.', items: 'string')]
        public array|Omitted $tags = new Omitted(),
        #[Field('Tags to add, each a name or an id; a name of no tag creates it. Keeps the others.', items: 'string')]
        public array|Omitted $addTags = new Omitted(),
        #[Field('Tags to take away, each a name or an id; one the project does not carry changes nothing.', items: 'string')]
        public array|Omitted $removeTags = new Omitted(),
    ) {
    }
}
