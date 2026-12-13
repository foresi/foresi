<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tags\Application;

use Foresi\Shared\Contract\UnitOfWork;

/**
 * Removes for good the tags that have been in the trash for more than 30 days,
 * as tasks are, and with each its links: the records keep it no more. Each link
 * removed is audited under its record, and the audit log keeps the tag.
 */
final readonly class PurgeTrashedTags
{
    public const int DAYS = 30;

    public function __construct(private TagsStore $store, private TagTargets $targets, private UnitOfWork $unit)
    {
    }

    /**
     * @return int how many tags were removed
     */
    public function run(\DateTimeImmutable $now): int
    {
        $expired = $this->store->trashedBefore($now->modify(\sprintf('-%d days', self::DAYS)));
        if ([] === $expired) {
            return 0;
        }
        $this->unit->run(function () use ($expired): void {
            foreach ($expired as $tag) {
                foreach ($this->store->linksOfTag($tag) as $link) {
                    $link->rootedAt($this->targets->auditRoot($link->kind(), $link->recordId()));
                    $this->store->remove($link);
                }
                $this->store->remove($tag);
            }
        });

        return \count($expired);
    }
}
