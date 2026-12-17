<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Work\Integration\Tags;

use Foresi\Shared\Contract\Refused;
use Foresi\Tags\Contract\TagAuditRoot;
use Foresi\Tags\Contract\Tags;
use Foresi\Tags\Contract\TagView;
use Foresi\Tests\Shared\Support\ScreenAddress;
use Foresi\Tests\Support\Rebuilt;
use Foresi\Tests\Work\Application\WorkTestCase;
use Foresi\Work\Application\Api\CreateProjectInput;
use Foresi\Work\Application\Api\UpdateProjectInput;
use Foresi\Work\Application\Api\WorkWrites;
use Foresi\Work\Application\ManageSharing;
use Foresi\Work\Application\ProjectTags;
use Foresi\Work\Application\WorkRefused;
use Foresi\Work\Domain\Project;
use Foresi\Work\Integration\Tags\ProjectTagTarget;

/**
 * Projects as records the Tags module tags (spec 36.18): whoever sees a project sees
 * its tags, a guest it is shared with too, but only who may change the project
 * changes them; what a kind other than a project answers; and a change of its tags
 * that records work.project.updated naming "tags".
 */
final class ProjectTagTargetTest extends WorkTestCase
{
    public function testWhoSeesAProjectSeesItsTagsAndWhoChangesItChangesThem(): void
    {
        $project = $this->project()->id();

        self::assertTrue($this->target()->canSee(ProjectTagTarget::KIND, $project));
        self::assertTrue($this->target()->canTag(ProjectTagTarget::KIND, $project));
        $this->signIn($this->member);
        self::assertTrue($this->target()->canTag(ProjectTagTarget::KIND, $project), 'a member of the firm');

        $this->signIn($this->guest);
        self::assertFalse($this->target()->canSee(ProjectTagTarget::KIND, $project), 'a guest the project is not shared with');
        self::assertFalse($this->target()->canTag(ProjectTagTarget::KIND, $project));

        $this->signIn($this->owner);
        self::getContainer()->get(ManageSharing::class)->shareProject($project, $this->guest->id());
        $this->signIn($this->guest);
        self::assertTrue($this->target()->canSee(ProjectTagTarget::KIND, $project), 'a guest it is shared with');
        self::assertFalse($this->target()->canTag(ProjectTagTarget::KIND, $project), 'a guest changes no project');
    }

    public function testAProjectIsNamedAndLinkedAndItsTagsAuditedUnderIt(): void
    {
        $project = $this->project()->id();

        self::assertSame('work.projects.title', $this->target()->kindLabel(ProjectTagTarget::KIND));
        self::assertSame('Website', $this->target()->label(ProjectTagTarget::KIND, $project));
        self::assertSame(ScreenAddress::of('/projects/'.$project), $this->target()->url(ProjectTagTarget::KIND, $project));
        self::assertEquals(new TagAuditRoot(Project::class, $project), $this->target()->auditRoot(ProjectTagTarget::KIND, $project));
    }

    public function testAnotherKindIsNoProject(): void
    {
        $project = $this->project()->id();

        self::assertFalse($this->target()->canSee('task', $project));
        self::assertNull($this->target()->label('task', $project));
        self::assertNull($this->target()->url('task', $project));
        self::assertNull($this->target()->auditRoot('task', $project));
        self::assertNull($this->target()->label(ProjectTagTarget::KIND, 'not-an-id'));
        $this->target()->tagsChanged('task', $project);
        self::assertSame([], $this->updates($project));
    }

    public function testAChangeOfItsTagsRecordsAnUpdateNamingThem(): void
    {
        $project = $this->project()->id();
        $urgent = $this->tag('Urgent');

        $this->projects->changeTags($project, [$urgent]);

        self::assertSame(['Urgent'], array_map(static fn (TagView $tag): string => $tag->name, self::getContainer()->get(Tags::class)->of(ProjectTagTarget::KIND, [$project])[$project] ?? []));
        self::assertSame([['project_id' => $project, 'custom_fields' => [], 'changed' => ['tags']]], $this->updates($project));

        $this->projects->edit($project, 'Website', null, 'The new one.');
        self::assertSame(['project_id' => $project, 'custom_fields' => [], 'changed' => []], $this->updates($project)[1] ?? null, 'an edit of its own fields names nothing else');
    }

    public function testAGuestChangesNoTagsOfAProjectSharedWithThem(): void
    {
        $project = $this->project()->id();
        self::getContainer()->get(ManageSharing::class)->shareProject($project, $this->guest->id());
        $this->signIn($this->guest);

        try {
            $this->projects->changeTags($project, null, ['Urgent']);
            self::fail('A guest changes no project.');
        } catch (WorkRefused $refused) {
            self::assertSame('not_allowed', $refused->reason);
        }
    }

    public function testThePortGivesTheTagsOfManyProjectsAndWhatTheirPageOffers(): void
    {
        $vip = $this->tag('VIP', 'amber');
        $website = $this->project()->id();
        $shop = $this->project()->id();
        $this->projects->changeTags($website, [$vip]);
        $this->projects->changeTags($shop, null, ['VIP', 'Design']);
        $tags = self::getContainer()->get(ProjectTags::class);

        $of = $tags->of([$website, $shop]);
        self::assertSame(['VIP'], array_column($of[$website] ?? [], 'name'));
        self::assertSame(['Design', 'VIP'], array_column($of[$shop] ?? [], 'name'));
        self::assertSame(['id' => $vip, 'name' => 'VIP', 'colour' => 'amber'], $tags->all()[1]);

        $panel = $tags->panel($website, '/projects');
        self::assertIsArray($panel['options']);
        self::assertSame(['value' => $vip, 'label' => 'VIP', 'tone' => 'amber'], $panel['options'][1]);
        self::assertSame([true, true, '/projects'], [$panel['canTag'], $panel['canCreate'], $panel['return']]);

        self::getContainer()->get(ManageSharing::class)->shareProject($website, $this->guest->id());
        $this->signIn($this->guest);
        $panel = $tags->panel($website, '/projects');
        self::assertSame([[], false, false], [$panel['options'], $panel['canTag'], $panel['canCreate']], 'a guest sees the tags, no picker');
        self::assertIsArray($panel['tags']);
        self::assertSame(['VIP'], array_column($panel['tags'], 'name'));
    }

    public function testWithoutTheTagsModuleAWriteThatNamesTagsIsRefused(): void
    {
        $container = self::getContainer();
        $writes = Rebuilt::with($container->get(WorkWrites::class), 'projects', Rebuilt::with($this->projects, 'tags', null));
        $project = $writes->createProject(new CreateProjectInput('Shop'));
        $writes->updateProject(new UpdateProjectInput($project, name: 'Online shop'));
        self::assertSame('Online shop', $this->em->find(Project::class, $project)?->name());

        foreach ([
            static fn () => $writes->createProject(new CreateProjectInput('Blog', tags: ['VIP'])),
            static fn () => $writes->createProject(new CreateProjectInput('Blog', tagIds: [])),
            static fn () => $writes->updateProject(new UpdateProjectInput($project, addTags: ['VIP'])),
            static fn () => $writes->updateProject(new UpdateProjectInput($project, removeTags: ['VIP'])),
        ] as $write) {
            try {
                $write();
                self::fail('A write naming tags was taken without the Tags module.');
            } catch (Refused $refused) {
                self::assertSame('tags_unavailable', $refused->reason());
            }
        }
    }

    private function target(): ProjectTagTarget
    {
        return self::getContainer()->get(ProjectTagTarget::class);
    }

    /**
     * @return list<array<mixed>> the payloads of work.project.updated of the project, oldest first
     *
     * @phpstan-impure
     */
    private function updates(string $projectId): array
    {
        $rows = $this->em->getConnection()->fetchFirstColumn("SELECT data FROM event_log WHERE name = 'work.project.updated' AND subject_id = ? ORDER BY id", [$projectId]);

        return array_map(static function (mixed $data): array {
            $payload = json_decode(\is_string($data) ? $data : '', true, flags: \JSON_THROW_ON_ERROR);
            self::assertIsArray($payload);

            return $payload;
        }, $rows);
    }
}
