<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Work\Integration\Tags\Ui;

use Foresi\Ui\Contract\Slot\SlotItem;
use Foresi\Ui\Contract\Slot\SlotProvider;
use Foresi\Work\Application\ProjectTags;
use Foresi\Work\Contract\ProjectSlots;

/**
 * The tags of a project among the facts under its header (spec 36.18), on its list
 * and its board: its tags as badges and, to whom may change the project, the picker,
 * which comes back to the page as shown. A guest it is shared with sees its tags but
 * no picker, and nothing when it carries none.
 */
final readonly class ProjectTagsFact implements SlotProvider
{
    public const string TEMPLATE = '@Work/projects/_tags_fact.html.twig';

    /** After the client, the deal and the budget. */
    private const int WEIGHT = 90;

    public function __construct(private ProjectTags $tags)
    {
    }

    public function items(string $slot, array $context): iterable
    {
        $projectId = $context['projectId'] ?? null;
        $return = $context['return'] ?? null;
        if (ProjectSlots::HEADER_FACTS !== $slot || !\is_string($projectId) || !\is_string($return)) {
            return [];
        }
        $panel = $this->tags->panel($projectId, $return);
        if (true !== $panel['canTag'] && [] === $panel['tags']) {
            return [];
        }

        return [new SlotItem(self::TEMPLATE, ['record_tags' => $panel], self::WEIGHT)];
    }
}
