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

    public function __construct(
        public string $requestId,
        public \DateTimeImmutable $at,
    ) {
        $this->afterwards = new \ArrayObject();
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
        return array_values($this->afterwards->getArrayCopy());
    }
}
