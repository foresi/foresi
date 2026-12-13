<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Timesheet\Infrastructure\Api;

use Foresi\Audit\Domain\ActorKind;
use Foresi\Audit\Domain\AuditEntry;
use Foresi\Identity\Application\ManageApiTokens;
use Foresi\Identity\Domain\ApiScope;
use Foresi\Identity\Domain\Role;
use Foresi\Party\Domain\Party;
use Foresi\Shared\Domain\Id;
use Foresi\Tests\Timesheet\Support\LogsTime;
use Foresi\Tests\Work\Infrastructure\Api\WorkApiTestCase;
use Foresi\Timesheet\Application\ManageTime;
use Foresi\Timesheet\Domain\TimeEntry;
use Foresi\Work\Application\ManageTasks;
use Foresi\Work\Domain\Project;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * A time entry changed, put in the trash and restored over REST and MCP, as
 * the time screens do it: by whoever logged it or an owner, with
 * time_entries:write, never once invoiced or while its timer runs.
 */
final class TimeEntryWritesApiTest extends WorkApiTestCase
{
    use LogsTime;

    private Project $website;
    private string $build;

    protected function setUp(): void
    {
        parent::setUp();
        $this->writer = $this->issued([ApiScope::from('time_entries:write')]);
        $this->website = $this->project();
        $this->build = $this->task($this->website, 'Build');
    }

    public function testAFieldLeftOutKeepsItsValue(): void
    {
        $entry = $this->logged($this->website, $this->build, 90, $this->user);

        $this->send('PATCH', $this->path($entry), ['note' => 'Templates', 'billable' => true]);

        self::assertResponseIsSuccessful();
        self::assertSame($entry, $this->at('data', 'id'));
        self::assertSame(['id' => $this->build, 'title' => 'Build'], $this->at('data', 'task'));
        self::assertSame(['2026-11-18', 90, null, 'Templates', true], [$this->at('data', 'worked_on'), $this->at('data', 'minutes'), $this->at('data', 'started_at'), $this->at('data', 'note'), $this->at('data', 'billable')]);

        $this->send('PATCH', $this->path($entry), ['task_id' => null, 'worked_on' => '2026-11-19', 'minutes' => 30, 'billable' => false]);

        self::assertResponseIsSuccessful();
        self::assertSame([null, '2026-11-19', 30, 'Templates', false], [$this->at('data', 'task'), $this->at('data', 'worked_on'), $this->at('data', 'minutes'), $this->at('data', 'note'), $this->at('data', 'billable')]);
        self::assertSame($this->website->id(), $this->at('data', 'project', 'id'));
        self::assertSame($this->membershipOf($this->user)->id(), $this->at('data', 'person', 'id'));
    }

    public function testTheTimeIsMinutesOrAStartAndAnEndAndStaysAsItIsWhenLeftOut(): void
    {
        $entry = $this->logged($this->website, null, 90, $this->user);

        $this->send('PATCH', $this->path($entry), ['started_at' => '2026-11-18T09:00:00+01:00', 'ended_at' => '2026-11-18T10:15:00+01:00']);
        self::assertResponseIsSuccessful();
        self::assertSame(75, $this->at('data', 'minutes'));
        self::assertIsString($this->at('data', 'started_at'));
        self::assertIsString($this->at('data', 'ended_at'));

        // A start and an end are kept, not turned into minutes.
        $this->send('PATCH', $this->path($entry), ['note' => 'Call']);
        self::assertResponseIsSuccessful();
        self::assertSame(75, $this->at('data', 'minutes'));
        self::assertIsString($this->at('data', 'started_at'));

        $this->send('PATCH', $this->path($entry), ['minutes' => 20]);
        self::assertResponseIsSuccessful();
        self::assertSame([20, null, null, 'Call'], [$this->at('data', 'minutes'), $this->at('data', 'started_at'), $this->at('data', 'ended_at'), $this->at('data', 'note')]);
    }

    /**
     * @param array<string, mixed>  $body
     * @param array<string, string> $problem
     */
    #[DataProvider('invalidChanges')]
    public function testAChangeNamesTheFieldItRefusesAndKeepsTheEntry(array $body, array $problem): void
    {
        $entry = $this->logged($this->website, $this->build, 90, $this->user);

        $this->send('PATCH', $this->path($entry), $body);

        $this->assertProblem(400, 'invalid_parameter', $problem);
        $this->get('/api/v1/time-entries', ['person' => 'me']);
        self::assertSame([90, '2026-11-18', ''], [$this->at('data', 0, 'minutes'), $this->at('data', 0, 'worked_on'), $this->at('data', 0, 'note')]);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, array<string, string>}>
     */
    public static function invalidChanges(): iterable
    {
        yield 'only an end' => [['ended_at' => '2026-11-18T10:00:00+01:00'], ['parameter' => 'minutes', 'reason' => 'duration']];
        yield 'only a start' => [['started_at' => '2026-11-18T10:00:00+01:00'], ['parameter' => 'minutes', 'reason' => 'duration']];
        yield 'minutes and an end' => [['minutes' => 30, 'ended_at' => '2026-11-18T10:00:00+01:00'], ['parameter' => 'minutes', 'reason' => 'duration']];
        yield 'no time' => [['minutes' => 0], ['parameter' => 'minutes', 'reason' => 'duration']];
        yield 'a day of another kind' => [['worked_on' => '18. 11. 2026'], ['parameter' => 'worked_on', 'reason' => 'date']];
        yield 'a start of another kind' => [['started_at' => '2026-11-18 09:00', 'ended_at' => '2026-11-18T10:00:00+01:00'], ['parameter' => 'started_at', 'reason' => 'date']];
        yield 'an end of another kind' => [['started_at' => '2026-11-18T09:00:00+01:00', 'ended_at' => '10:00'], ['parameter' => 'ended_at', 'reason' => 'date']];
        yield 'a note too long' => [['note' => str_repeat('a', TimeEntry::MAX_NOTE_LENGTH + 1)], ['parameter' => 'note']];
    }

    public function testATaskOfAnotherProjectIsRefused(): void
    {
        $entry = $this->logged($this->website, null, 30, $this->user);
        $other = $this->task($this->project('Shop'), 'Elsewhere');

        $this->send('PATCH', $this->path($entry), ['task_id' => $other]);
        $this->assertProblem(400, 'invalid_parameter', ['parameter' => 'task_id', 'reason' => 'time_task']);
        $this->send('PATCH', $this->path($entry), ['task_id' => Id::generate()]);
        $this->assertProblem(404, 'not_found');
    }

    public function testOnlyTheAuthorOrAnOwnerChangesTime(): void
    {
        $theirs = $this->logged($this->website, null, 60);

        $this->send('PATCH', $this->path($theirs), ['minutes' => 30]);
        $this->assertProblem(403, 'time_not_yours', ['detail' => 'Only whoever logged the time or an owner of the organisation may change it.']);
        $this->send('POST', $this->path($theirs).'/trash');
        $this->assertProblem(403, 'time_not_yours');

        $mine = $this->logged($this->website, null, 45, $this->user);
        $owner = $this->ownerToken();
        $this->send('PATCH', $this->path($mine), ['minutes' => 50], $owner);
        self::assertResponseIsSuccessful();
        self::assertSame(50, $this->at('data', 'minutes'));
        $this->send('POST', $this->path($mine).'/trash', secret: $owner);
        self::assertResponseIsSuccessful();
        $this->send('POST', $this->path($mine).'/restore', secret: $owner);
        self::assertResponseIsSuccessful();
    }

    public function testInvoicedTimeAndARunningTimerDoNotChange(): void
    {
        $invoiced = $this->logged($this->website, null, 60, $this->user);
        $this->em()->getConnection()->update('time_entry', ['invoice_line_id' => Id::generate()], ['id' => $invoiced]);

        $this->send('PATCH', $this->path($invoiced), ['minutes' => 30]);
        $this->assertProblem(409, 'time_invoiced', ['detail' => 'The time is invoiced and no longer changes.']);
        $this->send('POST', $this->path($invoiced).'/trash');
        $this->assertProblem(409, 'time_invoiced');

        $this->send('POST', '/api/v1/time-entries/timer', ['project_id' => $this->website->id()]);
        $timer = $this->at('data', 'id');
        self::assertIsString($timer);
        $this->send('PATCH', $this->path($timer), ['note' => 'Call']);
        $this->assertProblem(409, 'timer_running', ['detail' => 'The timer is running; stop it first.']);

        // A running timer goes to the trash stopped.
        $this->send('POST', $this->path($timer).'/trash');
        self::assertResponseIsSuccessful();
        $this->send('POST', $this->path($timer).'/restore');
        self::assertResponseIsSuccessful();
        self::assertFalse($this->at('data', 'running'));
    }

    public function testTimeGoesToTheTrashAndComesBack(): void
    {
        $entry = $this->logged($this->website, $this->build, 30, $this->user);

        $this->send('POST', $this->path($entry).'/trash');

        self::assertResponseIsSuccessful();
        self::assertSame(['id' => $entry, 'trashed' => true], $this->json()['data']);
        $this->get('/api/v1/time-entries', ['person' => 'me']);
        self::assertSame([], $this->ids());
        $this->send('PATCH', $this->path($entry), ['minutes' => 20]);
        $this->assertProblem(404, 'not_found');
        $this->send('POST', $this->path($entry).'/trash');
        $this->assertProblem(404, 'not_found');

        $this->send('POST', $this->path($entry).'/restore');

        self::assertResponseIsSuccessful();
        self::assertSame([$entry, 30, ['id' => $this->build, 'title' => 'Build']], [$this->at('data', 'id'), $this->at('data', 'minutes'), $this->at('data', 'task')]);
        $this->get('/api/v1/time-entries', ['person' => 'me']);
        self::assertSame([$entry], $this->ids());
        $this->send('POST', $this->path($entry).'/restore');
        $this->assertProblem(404, 'not_found');
        $this->send('POST', $this->path(Id::generate()).'/trash');
        $this->assertProblem(404, 'not_found');
    }

    public function testTimeOnATaskInTheTrashComesBackWithTheTask(): void
    {
        $entry = $this->logged($this->website, $this->build, 30, $this->user);
        $this->send('POST', $this->path($entry).'/trash');
        $this->as(fn () => $this->service(ManageTasks::class)->delete($this->build));

        $this->send('POST', $this->path($entry).'/restore');

        $this->assertProblem(409, 'time_task_in_trash', ['detail' => 'The task of the time is in the trash; restore it first.']);
    }

    public function testMcpAnswersAsRest(): void
    {
        $entry = $this->logged($this->website, $this->build, 30, $this->user);

        $changed = $this->mcpTool('foresi_update_time_entry', ['entry_id' => $entry, 'minutes' => 40, 'note' => 'Review', 'idempotency_key' => 'time-1']);
        self::assertFalse($changed['isError'] ?? false, json_encode($changed, \JSON_THROW_ON_ERROR));
        $this->get('/api/v1/time-entries', ['person' => 'me']);
        self::assertSame($this->at('data', 0), self::in($changed, 'structuredContent', 'data'));
        self::assertSame([40, 'Review'], [$this->at('data', 0, 'minutes'), $this->at('data', 0, 'note')]);

        $trashed = $this->mcpTool('foresi_trash_time_entry', ['entry_id' => $entry]);
        self::assertSame(['id' => $entry, 'trashed' => true], self::in($trashed, 'structuredContent', 'data'));

        $restored = $this->mcpTool('foresi_restore_time_entry', ['entry_id' => $entry]);
        $this->get('/api/v1/time-entries', ['person' => 'me']);
        self::assertSame($this->at('data', 0), self::in($restored, 'structuredContent', 'data'));

        $refused = $this->mcpTool('foresi_update_time_entry', ['entry_id' => Id::generate(), 'minutes' => 10]);
        self::assertTrue($refused['isError'] ?? false);
    }

    public function testARetryWithTheSameKeyActsOnce(): void
    {
        $entry = $this->logged($this->website, null, 30, $this->user);
        $this->patchWithKey($entry, ['minutes' => 45], 'time-key');
        self::assertResponseIsSuccessful();
        $first = $this->json()['data'];
        $this->as(fn () => $this->service(ManageTime::class)->edit($entry, null, new \DateTimeImmutable('2026-11-18'), 15, null, null, '', false), $this->user);

        $this->patchWithKey($entry, ['minutes' => 45], 'time-key');

        self::assertResponseIsSuccessful();
        self::assertSame('true', $this->client->getResponse()->headers->get('Idempotent-Replayed'));
        self::assertSame($first, $this->json()['data']);
        $this->get('/api/v1/time-entries', ['person' => 'me']);
        self::assertSame(15, $this->at('data', 0, 'minutes'));
    }

    public function testTheChangeIsAuditedAsTheToken(): void
    {
        $entry = $this->logged($this->website, null, 30, $this->user);

        $this->send('PATCH', $this->path($entry), ['minutes' => 45]);
        self::assertResponseIsSuccessful();

        $entries = $this->em()->getRepository(AuditEntry::class)->findBy(['entityClass' => TimeEntry::class, 'entityId' => $entry], ['id' => 'DESC']);
        self::assertNotEmpty($entries);
        self::assertSame([ActorKind::ApiToken, $this->user->id()], [$entries[0]->actorKind(), $entries[0]->userId()]);
    }

    public function testEachScopeIsKeptApart(): void
    {
        $entry = $this->logged($this->website, null, 30, $this->user);
        foreach ([$this->issued([ApiScope::from('tasks:write')]), $this->issued([ApiScope::from('time_entries:read')])] as $secret) {
            $this->send('PATCH', $this->path($entry), ['minutes' => 5], $secret);
            $this->assertProblem(403, 'insufficient_scope');
            $this->send('POST', $this->path($entry).'/trash', secret: $secret);
            $this->assertProblem(403, 'insufficient_scope');
            $this->send('POST', $this->path($entry).'/restore', secret: $secret);
            $this->assertProblem(403, 'insufficient_scope');
        }
        $this->get('/api/v1/time-entries', ['person' => 'me']);
        self::assertSame(30, $this->at('data', 0, 'minutes'));
    }

    public function testAGuestChangesNoTime(): void
    {
        $entry = $this->logged($this->website, null, 30);
        $membership = $this->membershipOf($this->user);
        $membership->changeRole(Role::Guest, $this->em()->find(Party::class, $this->customerId));
        $this->em()->flush();

        $this->send('PATCH', $this->path($entry), ['minutes' => 5]);
        self::assertContains($this->client->getResponse()->getStatusCode(), [401, 403, 404]);
        $this->send('POST', $this->path($entry).'/trash');
        self::assertContains($this->client->getResponse()->getStatusCode(), [401, 403, 404]);

        $this->em()->clear();
        self::assertSame([30, false], [$this->em()->find(TimeEntry::class, $entry)?->minutes(), $this->em()->find(TimeEntry::class, $entry)?->isDeleted()]);
    }

    private function path(string $entryId): string
    {
        return '/api/v1/time-entries/'.$entryId;
    }

    private function ownerToken(): string
    {
        return $this->flushed(fn (): string => self::getContainer()->get(ManageApiTokens::class)->issueAsOperator($this->owner->id(), 'Time', [ApiScope::from('time_entries:write')])->secret);
    }

    /**
     * @param array<string, mixed> $body
     */
    private function patchWithKey(string $entryId, array $body, string $key): void
    {
        $this->client->request('PATCH', $this->path($entryId), server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.$this->writer,
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_IDEMPOTENCY_KEY' => $key,
        ], content: json_encode($body, \JSON_THROW_ON_ERROR));
    }
}
