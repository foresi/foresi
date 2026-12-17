<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Privacy\Application;

use Foresi\Privacy\Domain\RequestRuleBroken;
use Foresi\Shared\Contract\RefusalKind;
use Foresi\Shared\Contract\Refused;

/**
 * What Privacy refuses, the same on the screen, over REST and over MCP (ADR 0032).
 */
final class PrivacyRefused extends \DomainException implements Refused
{
    /** The rules of a request that conflict with its state rather than with the input. */
    private const array CONFLICTS = ['closed', 'export_generating', 'not_an_erasure', 'already_erased', 'export_not_ready', 'no_user', 'already_filed'];

    private function __construct(private readonly string $reason, private readonly RefusalKind $kind, private readonly ?string $field, string $message)
    {
        parent::__construct($message);
    }

    public static function invalid(string $reason, string $field, string $message): self
    {
        return new self($reason, RefusalKind::Invalid, $field, $message);
    }

    public static function of(RequestRuleBroken $broken): self
    {
        $conflict = \in_array($broken->reason, self::CONFLICTS, true);

        return new self($broken->reason, $conflict ? RefusalKind::Conflict : RefusalKind::Invalid, $conflict ? null : $broken->field, $broken->getMessage());
    }

    public static function forbidden(): self
    {
        return new self('forbidden', RefusalKind::Forbidden, null, 'Only the owners of the firm handle the requests of people about their data.');
    }

    public static function notFound(): self
    {
        return new self('not_found', RefusalKind::NotFound, null, 'There is no privacy request with this id. Find it with foresi_list_privacy_requests.');
    }

    public static function exportNotReady(): self
    {
        return new self('export_not_ready', RefusalKind::NotFound, null, 'The export of this request is not ready. Start it, then wait until its state is ready.');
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
        return [];
    }
}
