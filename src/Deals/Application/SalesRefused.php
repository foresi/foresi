<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Deals\Application;

use Foresi\Deals\Domain\DealConflict;
use Foresi\Deals\Domain\InvalidField;
use Foresi\Shared\Contract\RefusalKind;
use Foresi\Shared\Contract\Refused;

/**
 * Why Sales refused a read or a write, as every surface answers it (ADR 0032):
 * the reason, its kind and the field it concerns.
 */
final class SalesRefused extends \DomainException implements Refused
{
    /**
     * @param array<string, bool|float|int|list<bool|float|int|string>|string|null> $details
     */
    private function __construct(private readonly string $reason, private readonly RefusalKind $kind, private readonly ?string $field, string $message, private readonly array $details = [])
    {
        parent::__construct($message);
    }

    public static function invalid(string $reason, string $field, string $message): self
    {
        return new self($reason, RefusalKind::Invalid, $field, $message);
    }

    /**
     * @param array<string, bool|float|int|list<bool|float|int|string>|string|null> $details what the caller needs to resolve it, such as the id of the record in the way
     */
    public static function conflict(string $reason, string $message, ?string $field = null, array $details = []): self
    {
        return new self($reason, RefusalKind::Conflict, $field, $message, $details);
    }

    public static function notFound(string $message): self
    {
        return new self('not_found', RefusalKind::NotFound, null, $message);
    }

    /**
     * A write names tags where the Tags module is not installed (spec 36.18).
     */
    public static function tagsUnavailable(): self
    {
        return new self('tags_unavailable', RefusalKind::Invalid, 'tags', 'This Foresi has no tags; leave tag_ids, tags, add_tags and remove_tags out.');
    }

    public static function forbidden(): self
    {
        return new self('forbidden', RefusalKind::Forbidden, null, 'Only the owners and members of the organisation work with its deals.');
    }

    /**
     * Runs a change of the domain and turns what it refuses into a refusal.
     *
     * @template T
     *
     * @param callable(): T $change
     *
     * @return T
     *
     * @throws self
     */
    public static function unless(callable $change): mixed
    {
        try {
            return $change();
        } catch (InvalidField $invalid) {
            throw self::invalid($invalid->reason, $invalid->field, $invalid->getMessage());
        } catch (DealConflict $conflict) {
            throw self::conflict($conflict->reason, $conflict->getMessage());
        }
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
