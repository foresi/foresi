<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Work\Infrastructure\Screen;

use Foresi\Audit\Application\HistoryStep;
use Foresi\Audit\Application\RecordHistory;
use Foresi\Identity\Application\UserRepository;
use Foresi\Instance\Application\InstanceClock;
use Foresi\Work\Application\ProjectTags;
use Foresi\Work\Application\VisibleWork;
use Foresi\Work\Application\WorkRefused;
use Foresi\Work\Application\WorkVisibility;
use Foresi\Work\Domain\Project;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The history of a project as the items of a Ui:Timeline: who created, changed,
 * archived or restored it, and the fields changed by their labels, the custom ones
 * the person sees among them, and the tags added to and taken from it by name. Its sections, statuses, shares and time are not told
 * here, as a person may not see each of them; who sees the project is told to
 * whom may share it, as the sharing dialog does.
 */
final readonly class ProjectHistory
{
    private const array FIELDS = [
        'name' => 'work.project.field.name',
        'description' => 'work.project.field.description',
        'client' => 'work.project.field.client',
        'workflowTemplate' => 'work.project.history.workflow',
    ];

    private const array SHARER_FIELDS = ['visibility' => 'work.sharing.visibility.legend'];

    public function __construct(
        private VisibleWork $work,
        private WorkVisibility $visibility,
        private RecordHistory $history,
        private UserRepository $users,
        private InstanceClock $clock,
        private TranslatorInterface $translator,
        private ?ProjectTags $tags = null,
    ) {
    }

    /**
     * @return list<array{time: string, datetime: string, icon: string, text: string}> newest first
     *
     * @throws WorkRefused when the project is unknown or not visible
     */
    public function of(string $projectId): array
    {
        $project = $this->work->project($projectId);
        $fields = self::FIELDS + ($this->visibility->canShare($project) ? self::SHARER_FIELDS : []);
        $steps = $this->history->of(Project::class, $project->id(), $fields, static fn (array $changes): ?string => match (true) {
            !\array_key_exists('archivedAt', $changes) => null,
            null === $changes['archivedAt'][1] => 'restored',
            default => 'archived',
        }, fn (string $class, array $changes): ?array => $this->tags?->historyChange($class, $changes));
        $names = $this->users->namesOf(array_values(array_unique(array_filter(array_map(static fn (HistoryStep $step): ?string => $step->userId, $steps), \is_string(...)))));

        return array_map(fn (HistoryStep $step): array => $this->item($step, $names), $steps);
    }

    /**
     * @param array<string, string> $names by user id
     *
     * @return array{time: string, datetime: string, icon: string, text: string}
     */
    private function item(HistoryStep $step, array $names): array
    {
        $parts = null === $step->event ? [] : [$this->translator->trans('work.project.history.event.'.$step->event)];
        if ([] !== $step->fields) {
            $parts[] = $this->translator->trans('work.project.history.fields', ['fields' => implode(', ', array_map($this->translator->trans(...), $step->fields))]);
        }
        foreach (['tags_added' => $step->added, 'tags_removed' => $step->removed] as $key => $tags) {
            if ([] !== $tags) {
                $parts[] = $this->translator->trans('work.project.history.'.$key, ['count' => \count($tags), 'names' => implode(', ', $tags)]);
            }
        }
        $at = $step->at->setTimezone($this->clock->timezone());

        return [
            'time' => $at->format($this->translator->trans('format.datetime')),
            'datetime' => $at->format(\DATE_ATOM),
            'icon' => match ($step->event) {
                HistoryStep::CREATED => 'plus',
                'archived' => 'archive',
                'restored' => 'archive-restore',
                default => 'pencil',
            },
            'text' => $this->translator->trans('work.project.history.entry', [
                'who' => $names[$step->userId ?? ''] ?? $this->translator->trans('work.project.history.system'),
                'what' => implode('; ', $parts),
            ]),
        ];
    }
}
