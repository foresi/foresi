<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Work\Application;

use Foresi\Audit\Application\AuditCorrelation;
use Foresi\Audit\Application\AuditTrail;
use Foresi\Shared\Contract\Refused;
use Foresi\Shared\Domain\Id;
use Foresi\Work\Application\WorkRefused;
use Foresi\Work\Domain\Priority;
use Foresi\Work\Domain\Section;
use Foresi\Work\Domain\StatusType;
use Foresi\Work\Domain\Task;
use Foresi\Work\Domain\WorkflowTemplate;

final class WorkRulesTest extends WorkTestCase
{
    public function testASectionIsKnownToStaffOnly(): void
    {
        $project = $this->project();
        $section = $this->sections->add($project->id(), 'Design');

        $this->assertRefused('unknown', fn () => $this->sections->rename(Id::generate(), 'Build'));
        $this->assertRefused('unknown', fn (): Task => $this->tasks->create(Id::generate(), 'Write the brief'));
        $this->signIn($this->guest);
        $this->assertRefused('unknown', fn () => $this->sections->rename($section->id(), 'Build'));
        $this->assertRefused('unknown', fn (): Task => $this->tasks->create($project->id(), 'Write the brief'));
    }

    public function testRemovingTheFirstSectionNumbersTheOthersAgain(): void
    {
        $project = $this->project();
        $design = $this->sections->add($project->id(), 'Design');
        $build = $this->sections->add($project->id(), 'Build');
        $test = $this->sections->add($project->id(), 'Test');

        $this->sections->remove($design->id());

        self::assertSame([0, 1], [$build->position(), $test->position()]);
        self::assertNull($this->em->find(Section::class, $design->id()));
    }

    public function testASectionMovedBeforeTheFirstGoesFirst(): void
    {
        $project = $this->project();
        $design = $this->sections->add($project->id(), 'Design');
        $build = $this->sections->add($project->id(), 'Build');
        $test = $this->sections->add($project->id(), 'Test');

        $this->sections->move($test->id(), -1);

        self::assertSame([0, 1, 2], [$test->position(), $design->position(), $build->position()]);
    }

    public function testATaskWithoutAStatusStartsInTheFirstOpenOne(): void
    {
        $project = $this->project();
        [$toDo] = $this->statuses($project);
        $this->workflow->add($project->id(), 'Backlog', StatusType::Active, 0);

        $task = $this->tasks->create($project->id(), 'Write the brief', priority: Priority::High);

        self::assertSame($toDo->id(), $task->status()->id());
        self::assertSame(Priority::High, $task->priority());
    }

    public function testAProjectKeepsItsDescription(): void
    {
        $project = $this->projects->create('Website', null, WorkflowTemplate::Simple, 'The new site');

        self::assertSame('The new site', $project->description());
    }

    public function testATaskDroppedInAColumnWithoutATargetGoesAfterItsLastTask(): void
    {
        $project = $this->project();
        [$toDo, $inProgress] = $this->statuses($project);
        $this->tasks->create($project->id(), 'A');
        $this->tasks->create($project->id(), 'B', statusId: $inProgress->id());
        $c = $this->tasks->create($project->id(), 'C');
        $d = $this->tasks->create($project->id(), 'D');

        $this->tasks->move($d->id(), $inProgress->id());

        self::assertSame([2, 3], [$d->position(), $c->position()]);
        self::assertSame($toDo->id(), $c->status()->id());
    }

    public function testATaskIsNotDroppedBeforeATaskOfAnotherLevel(): void
    {
        $project = $this->project();
        [$toDo] = $this->statuses($project);
        $first = $this->tasks->create($project->id(), 'First');
        $second = $this->tasks->create($project->id(), 'Second');
        $subtask = $this->tasks->create($project->id(), 'Subtask', parentId: $second->id());

        $this->assertRefused('unknown', fn () => $this->tasks->move($first->id(), $toDo->id(), $subtask->id()));
    }

    public function testOnlyKnownTagsAreSet(): void
    {
        self::needsTags();
        $task = $this->tasks->create($this->project()->id(), 'Write the brief');

        try {
            $this->tasks->changeTags($task->id(), [Id::generate()]);
            self::fail('An unknown tag is refused.');
        } catch (Refused $refused) {
            self::assertSame('tag_not_found', $refused->reason());
            self::assertSame('tagIds', $refused->field());
        }
    }

    public function testAStatusIsRemovedOnlyIntoAnotherStatusOfItsProject(): void
    {
        $project = $this->project();
        [, $inProgress] = $this->statuses($project);
        [$elsewhere] = $this->statuses($this->project());

        $this->assertRefused('target_status', fn () => $this->workflow->remove($inProgress->id(), $elsewhere->id()));
        $this->assertRefused('target_status', fn () => $this->workflow->remove($inProgress->id(), Id::generate()));
    }

    public function testAChangeIsSavedUnderOneCorrelationOfWork(): void
    {
        $task = $this->tasks->create($this->project()->id(), 'Write the brief');

        $created = $this->trail()->rootHistory(Task::class, $task->id())[0]->correlationId();

        self::assertMatchesRegularExpression('/^work:\S+$/', (string) $created);
    }

    public function testAChangeJoinsTheCorrelationAlreadyRunning(): void
    {
        $task = $this->tasks->create($this->project()->id(), 'Write the brief');

        self::getContainer()->get(AuditCorrelation::class)->within('outer', fn () => $this->tasks->rename($task->id(), 'Write the short brief'));

        self::assertSame('outer', array_last($this->trail()->rootHistory(Task::class, $task->id()))?->correlationId());
    }

    public function testAWorkRefusalTellsWhy(): void
    {
        self::assertSame('The name or title is empty or too long.', new WorkRefused('name')->getMessage());
        $this->assertRefused('parent', static fn (): mixed => WorkRefused::unlessNamed(static fn (): never => throw new WorkRefused('parent')));
        $this->assertRefused('name', static fn (): mixed => WorkRefused::unlessNamed(static fn (): never => throw new \DomainException('Too long.')));
    }

    private function trail(): AuditTrail
    {
        return self::getContainer()->get(AuditTrail::class);
    }

    private function assertRefused(string $reason, callable $change): void
    {
        try {
            $change();
            self::fail(sprintf('Expected the refusal "%s".', $reason));
        } catch (WorkRefused $refused) {
            self::assertSame($reason, $refused->reason);
        }
    }
}
