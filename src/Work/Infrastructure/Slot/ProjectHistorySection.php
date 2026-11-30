<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Work\Infrastructure\Slot;

use Foresi\Ui\Contract\Slot\SlotItem;
use Foresi\Ui\Contract\Slot\SlotProvider;
use Foresi\Work\Contract\ProjectSlots;
use Foresi\Work\Infrastructure\Controller\ProjectController;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The History tab of a project's page: the audit history of the project, loaded by
 * a lazy frame (ProjectController::history()). A guest the project is shared with
 * gets it too, as they get the history of a task.
 */
final readonly class ProjectHistorySection implements SlotProvider
{
    public const string KEY = 'history';

    /** After the sections of other modules, such as the activities at 10 and the budget at 20. */
    private const int WEIGHT = 90;

    public function __construct(private UrlGeneratorInterface $urls, private TranslatorInterface $translator)
    {
    }

    public function items(string $slot, array $context): iterable
    {
        $id = $context['projectId'] ?? null;
        if (ProjectSlots::SECTIONS !== $slot || !\is_string($id)) {
            return [];
        }

        return [new SlotItem(data: [
            'key' => self::KEY,
            'label' => $this->translator->trans('work.project.tab.history'),
            'href' => $this->urls->generate(ProjectController::HISTORY_ROUTE, ['id' => $id]),
        ], weight: self::WEIGHT)];
    }
}
