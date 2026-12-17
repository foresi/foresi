<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Work\Infrastructure\Api;

use Foresi\Shared\Domain\Id;
use Foresi\Work\Application\ManageProjects;
use Foresi\Work\Infrastructure\Mcp\GetProjectTool;
use Foresi\Work\Infrastructure\Mcp\SearchProjectsTool;

/**
 * The tags of projects over REST and MCP (spec 36.18): written by id, by name or one
 * by one, refused when a write mixes the ways, answered with each project, and a
 * filter of the list by ids or names.
 */
final class ProjectTagsApiTest extends WorkApiTestCase
{
    protected function setUp(): void
    {
        self::needsTags();
        parent::setUp();
    }

    public function testAProjectIsCreatedWithItsTagsByIdOrByName(): void
    {
        $retainer = $this->tag('Retainer');

        $this->send('POST', '/api/v1/projects', ['name' => 'Website', 'tag_ids' => [$retainer]]);
        self::assertResponseStatusCodeSame(201);
        self::assertSame([['id' => $retainer, 'name' => 'Retainer', 'colour' => 'green']], $this->at('data', 'tags'));
        $id = $this->at('data', 'id');
        self::assertIsString($id);
        $created = $this->json()['data'];
        $this->get('/api/v1/projects/'.$id, secret: $this->writer);
        self::assertSame($created, $this->json()['data'], 'the answer of the write is what a read answers');

        $this->send('POST', '/api/v1/projects', ['name' => 'Office move', 'tags' => ['retainer', 'Internal']]);
        self::assertResponseStatusCodeSame(201);
        self::assertSame(['Internal', 'Retainer'], $this->column('name', 'data', 'tags'), 'a name whatever its case; one of no tag creates it');

        $this->send('POST', '/api/v1/projects', ['name' => 'Mixed', 'tag_ids' => [$retainer], 'tags' => ['Internal']]);
        $this->assertProblem(400, 'invalid_parameter');
        self::assertSame(['tags', 'tags_conflict'], [$this->at('parameter'), $this->at('reason')]);
        self::assertSame(0, $this->em()->getConnection()->fetchOne("SELECT COUNT(*) FROM project WHERE name = 'Mixed'"), 'nothing is stored');
    }

    public function testAProjectsTagsAreReplacedOrChangedOneByOne(): void
    {
        $urgent = $this->tag('Urgent');
        $id = $this->project()->id();

        $this->send('PATCH', '/api/v1/projects/'.$id, ['tags' => ['urgent', 'Retainer']]);
        self::assertResponseIsSuccessful();
        self::assertSame(['Retainer', 'Urgent'], $this->column('name', 'data', 'tags'));

        $this->send('PATCH', '/api/v1/projects/'.$id, ['add_tags' => ['Soon'], 'remove_tags' => [$urgent, 'Nothing']]);
        self::assertResponseIsSuccessful();
        self::assertSame(['Retainer', 'Soon'], $this->column('name', 'data', 'tags'));
        self::assertSame('Website', $this->at('data', 'name'), 'what is left out is kept');

        $this->send('PATCH', '/api/v1/projects/'.$id, ['name' => 'Renamed', 'tag_ids' => [$urgent], 'add_tags' => ['Soon']]);
        $this->assertProblem(400, 'invalid_parameter');
        self::assertSame(['tags', 'tags_conflict'], [$this->at('parameter'), $this->at('reason')]);
        $this->send('PATCH', '/api/v1/projects/'.$id, ['tag_ids' => [Id::generate()]]);
        $this->assertProblem(400, 'invalid_parameter');
        self::assertSame(['tag_ids', 'tag_not_found'], [$this->at('parameter'), $this->at('reason')]);
        $this->get('/api/v1/projects/'.$id, secret: $this->writer);
        self::assertSame('Website', $this->at('data', 'name'), 'a refused write stores nothing');

        $this->send('PATCH', '/api/v1/projects/'.$id, ['tag_ids' => []]);
        self::assertSame([], $this->at('data', 'tags'));
    }

    public function testEachChangeOfTheTagsRecordsAnUpdateNamingThem(): void
    {
        $id = $this->project()->id();

        $this->send('PATCH', '/api/v1/projects/'.$id, ['description' => 'The new site.', 'add_tags' => ['Retainer']]);
        self::assertResponseIsSuccessful();

        $updates = array_map(static fn (mixed $data): mixed => json_decode(\is_string($data) ? $data : '', true, flags: \JSON_THROW_ON_ERROR), $this->em()->getConnection()->fetchFirstColumn("SELECT data FROM event_log WHERE name = 'work.project.updated' ORDER BY id"));
        self::assertSame([
            ['project_id' => $id, 'custom_fields' => [], 'changed' => []],
            ['project_id' => $id, 'custom_fields' => [], 'changed' => ['tags']],
        ], $updates);
    }

    public function testTheListIsFilteredByTagsByIdOrByNameOverRestAndMcp(): void
    {
        $design = $this->tag('Design');
        $tagged = $this->project('Website')->id();
        $other = $this->project('Office move')->id();
        $this->as(fn () => $this->service(ManageProjects::class)->changeTags($tagged, [$design]));

        $this->get('/api/v1/projects', ['tag' => $design]);
        self::assertSame([$tagged], $this->column('id', 'data'));
        self::assertSame([['id' => $design, 'name' => 'Design', 'colour' => 'green']], $this->at('data', 0, 'tags'));
        $this->get('/api/v1/projects', ['tag' => 'design, Nothing']);
        self::assertSame([$tagged], $this->column('id', 'data'), 'a name whatever its case, one of no tag matching nothing');
        $this->get('/api/v1/projects', ['tag' => 'Nothing']);
        self::assertSame([], $this->column('id', 'data'), 'a filter that names no tag finds no project');
        $this->get('/api/v1/projects');
        self::assertSame([$other, $tagged], $this->column('id', 'data'));
        self::assertSame([], $this->at('data', 0, 'tags'));

        self::assertSame($this->rest('/api/v1/projects', ['tag' => 'DESIGN']), self::wire($this->call(SearchProjectsTool::class, ['tag' => ['DESIGN']])->data)['items']);
        self::assertSame([$tagged], self::itemIds($this->call(SearchProjectsTool::class, ['tag' => [$design]])));
        self::assertSame([], self::itemIds($this->call(SearchProjectsTool::class, ['tag' => ['Nothing']])));
        $project = self::wire($this->call(GetProjectTool::class, ['project_id' => $tagged])->data);
        self::assertIsArray($project['tags']);
        self::assertSame(['Design'], array_column($project['tags'], 'name'));
    }
}
