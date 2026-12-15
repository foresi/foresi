<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Work\Integration\Tags;

use Foresi\Shared\Contract\Event\EventRecorder;
use Foresi\Shared\Domain\Id;
use Foresi\Tags\Contract\TagAuditRoot;
use Foresi\Tags\Contract\TagTarget;
use Foresi\Work\Application\Projects;
use Foresi\Work\Application\VisibleWork;
use Foresi\Work\Application\WorkRefused;
use Foresi\Work\Application\WorkVisibility;
use Foresi\Work\Contract\Event\ProjectUpdated;
use Foresi\Work\Domain\Project;
use Foresi\Work\Infrastructure\Controller\ProjectController;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * The projects carry the firm's tags (spec 36.18): whoever sees a project sees its
 * tags, a guest it is shared with too; whoever may change the project, the owners and
 * members of the firm, changes them, an archived project's too. Each change is in the
 * project's history and records a work.project.updated naming "tags".
 */
final readonly class ProjectTagTarget implements TagTarget
{
    public const string KIND = 'project';

    public function __construct(
        private VisibleWork $work,
        private WorkVisibility $visibility,
        private Projects $projects,
        private EventRecorder $events,
        private UrlGeneratorInterface $urls,
    ) {
    }

    public function kinds(): array
    {
        return [self::KIND];
    }

    public function kindLabel(string $kind): string
    {
        return 'work.projects.title';
    }

    public function canSee(string $kind, string $id): bool
    {
        return $this->project($kind, $id) instanceof Project;
    }

    public function canTag(string $kind, string $id): bool
    {
        return $this->canSee($kind, $id) && $this->visibility->canManage();
    }

    public function label(string $kind, string $id): ?string
    {
        return $this->project($kind, $id)?->name();
    }

    public function url(string $kind, string $id): ?string
    {
        return $this->project($kind, $id) instanceof Project ? $this->urls->generate(ProjectController::PROJECT_ROUTE, ['id' => $id]) : null;
    }

    public function auditRoot(string $kind, string $id): ?TagAuditRoot
    {
        return self::KIND === $kind ? new TagAuditRoot(Project::class, $id) : null;
    }

    public function tagsChanged(string $kind, string $id): void
    {
        // A merge of tags reaches every project, those the person does not see too.
        $project = self::KIND === $kind && Id::isValid($id) ? $this->projects->project($id) : null;
        if ($project instanceof Project) {
            $this->events->record(new ProjectUpdated($project->id(), changed: [ProjectUpdated::TAGS]));
        }
    }

    private function project(string $kind, string $id): ?Project
    {
        if (self::KIND !== $kind || !Id::isValid($id)) {
            return null;
        }
        try {
            return $this->work->project($id);
        } catch (WorkRefused) {
            return null;
        }
    }
}
