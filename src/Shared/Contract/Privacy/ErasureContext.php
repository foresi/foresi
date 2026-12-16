<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Shared\Contract\Privacy;

/**
 * The erasure a module takes part in (ADR 0058): the request it answers and
 * its time, the same for every module.
 *
 * When the period of the records a source retained ends, Foresi calls the
 * source again with only those records and retentionEnded set: the source
 * erases them then, as it erases a record it need not keep. The person's
 * names and addresses are known by then only from the records themselves.
 *
 * What cannot be undone with the database, such as deleting a file, a module
 * leaves to afterwards(): Foresi runs it once the erasure of every module is
 * stored, and never when the erasure fails or is only planned.
 *
 * @since module API 3.21
 */
final readonly class ErasureContext
{
    /** @var \ArrayObject<int, \Closure(): void> */
    private \ArrayObject $afterwards;

    /** @var array<string, int> by record kind and id */
    private array $deletions;

    /**
     * @param list<array{string, string}> $deletions      the deletable found records, by kind and id, the owner chose to delete whole (since module API 4.1)
     * @param bool                         $retentionEnded whether the records found are the source's own retained records whose period has ended, to erase now as it erases any record it need not keep (since module API 4.2)
     */
    public function __construct(
        public string $requestId,
        public \DateTimeImmutable $at,
        array $deletions = [],
        public bool $retentionEnded = false,
    ) {
        $this->afterwards = new \ArrayObject();
        $this->deletions = array_flip(array_map(static fn (array $deletion): string => $deletion[0]."\0".$deletion[1], $deletions));
    }

    /**
     * Whether the owner chose to delete this deletable found record whole
     * (FoundRecord::$deletable), rather than have its mentions replaced.
     *
     * @since module API 4.1
     */
    public function deletes(string $record, string $id): bool
    {
        return isset($this->deletions[$record."\0".$id]);
    }

    /**
     * Work to do once the erasure is stored, such as deleting a file; a
     * failure of it leaves the erasure stored.
     *
     * @param \Closure(): void $work
     *
     * @since module API 4.1
     */
    public function afterwards(\Closure $work): void
    {
        $this->afterwards->append($work);
    }

    /**
     * The work left to afterwards(), in the order it was left; for Foresi,
     * which runs it.
     *
     * @return list<\Closure(): void>
     *
     * @internal
     */
    public function workAfterwards(): array
    {
        return iterator_to_array($this->afterwards, false);
    }
}
