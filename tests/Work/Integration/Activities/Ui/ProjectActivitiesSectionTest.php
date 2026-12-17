<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Work\Integration\Activities\Ui;

use Foresi\Identity\Contract\StaffCheck;
use Foresi\Tests\Work\Application\WorkTestCase;
use Foresi\Work\Application\ManageSharing;
use Foresi\Work\Contract\ProjectSlots;
use Foresi\Work\Integration\Activities\Ui\ProjectActivitiesSection;

/**
 * The Activities tab of a project, a screen: offered to the staff in the
 * sections of the project, never to a guest.
 */
final class ProjectActivitiesSectionTest extends WorkTestCase
{
    public function testTheActivitiesTabIsTheStaffsOnly(): void
    {
        $container = self::getContainer();
        $section = new ProjectActivitiesSection($container->get('router'), $container->get('translator'), $container->get(StaffCheck::class));
        $project = $this->project();
        $context = ['projectId' => $project->id(), 'clientId' => null, 'return' => '/projects/'.$project->id()];

        $items = [...$section->items(ProjectSlots::SECTIONS, $context)];
        self::assertCount(1, $items);
        self::assertSame('activities', $items[0]->data['key']);
        self::assertSame('/activities/for/project/'.$project->id().'?return=/projects/'.$project->id(), $items[0]->data['href']);
        self::assertSame([], [...$section->items(ProjectSlots::HEADER_FACTS, $context)]);

        // Activities is the staff's: a guest the project is shared with gets no tab.
        /** @var ManageSharing $sharing */
        $sharing = $container->get(ManageSharing::class);
        $sharing->shareProject($project->id(), $this->guest->id());
        $this->signIn($this->guest);
        self::assertSame([], [...$section->items(ProjectSlots::SECTIONS, $context)]);
    }
}
