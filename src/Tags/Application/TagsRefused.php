<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tags\Application;

use Foresi\Shared\Contract\RefusalKind;
use Foresi\Shared\Contract\Refused;

/**
 * What Tags refuses, the same on the screen, over REST and over MCP (ADR 0032).
 */
final class TagsRefused extends \DomainException implements Refused
{
    /**
     * @param array<string, scalar|list<scalar>|null> $details
     */
    private function __construct(private readonly string $reason, private readonly RefusalKind $kind, private readonly ?string $field, string $message, private readonly array $details = [])
    {
        parent::__construct($message);
    }

    public static function invalid(string $reason, string $field, string $message): self
    {
        return new self($reason, RefusalKind::Invalid, $field, $message);
    }

    public static function forbidden(): self
    {
        return new self('forbidden', RefusalKind::Forbidden, null, 'Only the owners and members of the firm manage its tags.');
    }

    public static function notFound(): self
    {
        return new self('not_found', RefusalKind::NotFound, null, 'There is no tag with this id. Find it with foresi_list_tags.');
    }

    public static function recordNotFound(string $kind): self
    {
        return new self('not_found', RefusalKind::NotFound, null, \sprintf('There is no %s with this id whose tags you may change.', $kind));
    }

    public static function tagNotFound(string $field, string $id): self
    {
        return new self('tag_not_found', RefusalKind::Invalid, $field, \sprintf('There is no tag %s out of the trash. Find the tags with foresi_list_tags.', $id), ['tag_id' => $id]);
    }

    public static function tagNamed(string $field, string $name): self
    {
        return new self('tag_not_found', RefusalKind::Invalid, $field, \sprintf('There is no tag named "%s", and only the owners and members of the firm create tags. Find the tags with foresi_list_tags.', $name), ['name' => $name]);
    }

    public static function changeConflict(): self
    {
        return new self('tags_conflict', RefusalKind::Invalid, 'tags', 'Give the tags by ids (tag_ids) or by names (tags), or add and remove some (add_tags, remove_tags): one of these ways in one write.');
    }

    public static function nameTaken(string $existingId): self
    {
        return new self('name_taken', RefusalKind::Conflict, 'name', 'Another tag has this name, whatever its case. Use that tag, or merge the two.', ['existing_id' => $existingId]);
    }

    public static function restoreTaken(string $existingId): self
    {
        return new self('name_taken', RefusalKind::Conflict, null, 'Another tag has taken the name of this one. Rename that tag first, or merge it into this one after the restore.', ['existing_id' => $existingId]);
    }

    public static function trashed(): self
    {
        return new self('trashed', RefusalKind::Conflict, null, 'The tag is in the trash. Restore it with foresi_restore_tag first.');
    }

    public static function mergeIntoItself(): self
    {
        return new self('merge_into_itself', RefusalKind::Invalid, 'mergedTagIds', 'A tag cannot be merged into itself.');
    }

    public function reason(): string
    {
        return $this->reason;
    }

    public function kind(): RefusalKind
    {
        return $this->kind;
    }

    public function field(): ?string
    {
        return $this->field;
    }

    public function details(): array
    {
        return $this->details;
    }
}
