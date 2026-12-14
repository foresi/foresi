<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Tags\Application;

use Foresi\Audit\Domain\AuditAction;
use Foresi\Audit\Domain\AuditEntry;
use Foresi\Tags\Application\Api\TrashTagInput;
use Foresi\Tags\Application\PurgeTagTrashDaily;
use Foresi\Tags\Application\PurgeTrashedTags;
use Foresi\Tags\Domain\Tag;
use Foresi\Tags\Domain\TagLink;
use Foresi\Tests\Tags\Fixtures\FixtureNote;
use Foresi\Tests\Tags\Support\TagsTestCase;

/**
 * A tag 30 days in the trash is gone for good, with its links, each removal in
 * the history of its record.
 */
final class PurgeTrashedTagsTest extends TagsTestCase
{
    private const string NOTE = '0193a000-0000-7000-8000-00000000000a';

    public function testATagThirtyDaysInTheTrashIsGoneWithItsLinks(): void
    {
        $old = $this->tag('Old');
        $fresh = $this->tag('Fresh');
        $live = $this->tag('Live');
        $this->tagNote(self::NOTE, [$old, $fresh, $live]);
        $this->writes()->trash(new TrashTagInput($old->id()));
        $this->clock->modify('+1 day');
        $this->writes()->trash(new TrashTagInput($fresh->id()));
        $this->clock->modify('+29 days +1 second');
        $this->em->clear();

        $purge = self::getContainer()->get(PurgeTrashedTags::class);
        self::assertSame(1, $purge->run(\DateTimeImmutable::createFromInterface($this->clock->now())));
        $this->em->clear();

        self::assertSame(['Fresh', 'Live'], $this->tagNames());
        self::assertCount(2, $this->em->getRepository(TagLink::class)->findAll());
        $removed = $this->em->getRepository(AuditEntry::class)->findBy(['entityClass' => TagLink::class, 'action' => AuditAction::Deleted]);
        self::assertCount(1, $removed);
        self::assertSame([FixtureNote::class, self::NOTE], [$removed[0]->rootClass(), $removed[0]->rootId()]);
        self::assertSame(0, $purge->run(\DateTimeImmutable::createFromInterface($this->clock->now())), 'Nothing more is due.');
    }

    public function testTheDailyJobPurgesFromThreeInTheMorning(): void
    {
        $job = new PurgeTagTrashDaily(self::getContainer()->get(PurgeTrashedTags::class), $this->clock);
        $old = $this->tag('Old');
        $this->writes()->trash(new TrashTagInput($old->id()));
        $this->clock->modify('+31 days');

        self::assertSame('tags-trash-purge', $job->name());
        $zone = new \DateTimeZone('UTC');
        self::assertSame($job->period(new \DateTimeImmutable('2026-12-14 03:00:00'), $zone), $job->period(new \DateTimeImmutable('2026-12-15 02:59:00'), $zone));
        self::assertNotSame($job->period(new \DateTimeImmutable('2026-12-14 02:59:00'), $zone), $job->period(new \DateTimeImmutable('2026-12-14 03:00:00'), $zone));
        $job->run(null);
        $this->em->clear();

        self::assertSame([], $this->tagNames());
    }

    /**
     * @return list<string>
     */
    private function tagNames(): array
    {
        $names = array_map(static fn (Tag $tag): string => $tag->name(), $this->em->getRepository(Tag::class)->findAll());
        sort($names);

        return $names;
    }
}
