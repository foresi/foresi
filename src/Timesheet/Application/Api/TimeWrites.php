<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Timesheet\Application\Api;

use Foresi\Shared\Contract\Operation\Omitted;
use Foresi\Timesheet\Application\ManageTime;
use Foresi\Timesheet\Application\TimeEntryRow;
use Foresi\Timesheet\Application\TimeQueries;
use Foresi\Timesheet\Application\TimeRefused;
use Foresi\Work\Application\WorkRefused;

/**
 * The writes of time over the API and MCP (ADR 0032). Each runs the use case
 * the time screens run, so the same rules decide who may. Every method answers
 * the id of the entry to read back.
 */
final readonly class TimeWrites
{
    public function __construct(private ManageTime $time, private TimeQueries $queries)
    {
    }

    /**
     * @throws TimeRefused|WorkRefused
     */
    public function logTime(LogTimeInput $input): string
    {
        return $this->time->log(
            $input->projectId,
            $input->taskId,
            $this->day($input->workedOn, 'workedOn'),
            $input->minutes,
            $this->moment($input->startedAt, 'startedAt'),
            $this->moment($input->endedAt, 'endedAt'),
            $input->note,
            $input->billable,
        )->id();
    }

    /**
     * @throws TimeRefused|WorkRefused
     */
    public function startTimer(StartTimerInput $input): string
    {
        return $this->time->startTimer($input->projectId, $input->taskId, $input->note, $input->billable)->id();
    }

    /**
     * @throws TimeRefused when the entry is not the running timer of the person
     */
    public function stopTimer(StopTimerInput $input): string
    {
        $running = $this->queries->running();
        if (!$running instanceof TimeEntryRow || $running->id !== $input->entryId) {
            throw new TimeRefused('timer_not_running', 'entryId');
        }

        $this->time->stopTimer();

        return $input->entryId;
    }

    /**
     * Changes what is given and keeps the rest as stored: the time stays its
     * start and end when it was timed, its minutes otherwise.
     *
     * @throws TimeRefused|WorkRefused
     */
    public function updateEntry(UpdateTimeEntryInput $input): string
    {
        $entry = $this->queries->entry($input->entryId) ?? throw new TimeRefused('unknown');
        [$minutes, $startedAt, $endedAt] = $input->minutes instanceof Omitted && $input->startedAt instanceof Omitted && $input->endedAt instanceof Omitted
            ? [$entry->startedAt instanceof \DateTimeImmutable ? null : $entry->minutes, $entry->startedAt, $entry->endedAt]
            : [$input->minutes instanceof Omitted ? null : $input->minutes, $this->given($input->startedAt, 'startedAt'), $this->given($input->endedAt, 'endedAt')];
        $this->time->edit(
            $entry->id,
            $input->taskId instanceof Omitted ? $entry->taskId : $input->taskId,
            $input->workedOn instanceof Omitted ? $entry->workedOn : $this->day($input->workedOn, 'workedOn'),
            $minutes,
            $startedAt,
            $endedAt,
            $input->note instanceof Omitted ? $entry->note : $input->note,
            $input->billable instanceof Omitted ? $entry->billable : $input->billable,
        );

        return $entry->id;
    }

    /**
     * @throws TimeRefused|WorkRefused
     */
    public function trashEntry(TrashTimeEntryInput $input): string
    {
        return $this->time->delete($input->entryId)->id();
    }

    /**
     * @throws TimeRefused|WorkRefused
     */
    public function restoreEntry(RestoreTimeEntryInput $input): string
    {
        return $this->time->restore($input->entryId)->id();
    }

    private function given(string|Omitted $value, string $field): ?\DateTimeImmutable
    {
        return $value instanceof Omitted ? null : $this->moment($value, $field);
    }

    private function day(string $value, string $field): \DateTimeImmutable
    {
        $day = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        if (!$day instanceof \DateTimeImmutable || $day->format('Y-m-d') !== $value) {
            throw new TimeRefused('date', $field);
        }

        return $day;
    }

    private function moment(?string $value, string $field): ?\DateTimeImmutable
    {
        if (null === $value) {
            return null;
        }
        $moment = \DateTimeImmutable::createFromFormat(\DATE_ATOM, $value);
        if (!$moment instanceof \DateTimeImmutable) {
            throw new TimeRefused('date', $field);
        }

        return $moment;
    }
}
