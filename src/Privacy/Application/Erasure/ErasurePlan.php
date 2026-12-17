<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Privacy\Application\Erasure;

use Foresi\Shared\Contract\Privacy\ErasureResult;
use Foresi\Shared\Contract\Privacy\RecordErasure;

/**
 * What the erasure of a request's person does, module by module: before the
 * owner confirms it, the plan; after, what it did (erasedAt).
 */
final readonly class ErasurePlan
{
    /**
     * @param list<ModuleErasure> $modules        only the modules that keep something about the person, by id
     * @param int                 $historyEntries how many entries of the audit log lose the person's values (ADR 0062)
     */
    public function __construct(
        public string $requestId,
        public array $modules,
        public ?\DateTimeImmutable $erasedAt = null,
        public int $historyEntries = 0,
    ) {
    }

    public function isDone(): bool
    {
        return $this->erasedAt instanceof \DateTimeImmutable;
    }

    public function count(ErasureResult $result): int
    {
        return array_sum(array_map(static fn (ModuleErasure $module): int => \count($module->with($result)), $this->modules));
    }

    /**
     * @return list<array{string, RecordErasure}> the module and the record of everything kept on a legal basis
     */
    public function retained(): array
    {
        $retained = [];
        foreach ($this->modules as $module) {
            foreach ($module->with(ErasureResult::Retained) as $record) {
                $retained[] = [$module->module, $record];
            }
        }

        return $retained;
    }

    public function choiceCount(): int
    {
        return array_sum(array_map(static fn (ModuleErasure $module): int => \count($module->choices), $this->modules));
    }

    public function mentionCount(): int
    {
        return array_sum(array_map(static fn (ModuleErasure $module): int => \count($module->mentions), $this->modules));
    }
}
