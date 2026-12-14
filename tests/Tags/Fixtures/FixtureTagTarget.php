<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Tags\Fixtures;

use Foresi\Tags\Contract\TagAuditRoot;
use Foresi\Tags\Contract\TagTarget;

/**
 * The notes and memos of a module only the tests have, which carry tags: every note
 * exists and may be tagged unless a test says otherwise, and the target keeps
 * which notes it was told about.
 */
final class FixtureTagTarget implements TagTarget
{
    public const string KIND = 'fixture_note';
    public const string MEMO = 'fixture_memo';

    /** @var list<string> */
    public array $locked = [];

    /** @var list<string> the notes whose tags changed, in order */
    public array $changed = [];

    public function kinds(): array
    {
        return [self::KIND, self::MEMO];
    }

    public function kindLabel(string $kind): string
    {
        return self::MEMO === $kind ? 'Memos' : 'Notes';
    }

    public function canSee(string $kind, string $id): bool
    {
        return true;
    }

    public function canTag(string $kind, string $id): bool
    {
        return !\in_array($id, $this->locked, true);
    }

    public function label(string $kind, string $id): string
    {
        return 'Note '.$id;
    }

    public function url(string $kind, string $id): string
    {
        return '/fixture-notes/'.$id;
    }

    public function auditRoot(string $kind, string $id): TagAuditRoot
    {
        return new TagAuditRoot(FixtureNote::class, $id);
    }

    public function tagsChanged(string $kind, string $id): void
    {
        $this->changed[] = $id;
    }
}
