<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Shared\Contract\Privacy;

/**
 * What the erasure did with one record (ADR 0058). A retained record says
 * until when and why: the legal basis, such as a section of a law, as the
 * module that keeps it names it, and the day its retention ends, or null
 * while it is not known yet.
 *
 * @since module API 3.21
 */
final readonly class RecordErasure
{
    private function __construct(
        public string $record,
        public string $id,
        public ErasureResult $result,
        public ?\DateTimeImmutable $retainedUntil = null,
        public ?string $legalBasis = null,
    ) {
    }

    public static function erased(string $record, string $id): self
    {
        return new self($record, $id, ErasureResult::Erased);
    }

    public static function deleted(string $record, string $id): self
    {
        return new self($record, $id, ErasureResult::Deleted);
    }

    /**
     * @since module API 4.1
     */
    public static function kept(string $record, string $id): self
    {
        return new self($record, $id, ErasureResult::Kept);
    }

    public static function retained(string $record, string $id, string $legalBasis, ?\DateTimeImmutable $until): self
    {
        if ('' === trim($legalBasis)) {
            throw new \InvalidArgumentException('A retained record names the legal basis it is kept on.');
        }

        return new self($record, $id, ErasureResult::Retained, $until, $legalBasis);
    }
}
