<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Shared\Infrastructure\Operation;

use Foresi\Shared\Contract\Mcp\StaffOnlyTool;
use Foresi\Shared\Contract\Mcp\ToolOutput;
use Foresi\Shared\Contract\Mcp\ToolRefusal;
use Foresi\Shared\Contract\Mcp\WriteTool;
use Foresi\Shared\Contract\Refused;
use Foresi\Shared\Infrastructure\Field\CustomFieldSchema;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * The MCP tool of a declared operation: its schema from the input, its hints
 * from the declaration, and the same runner as REST. The call path of every
 * write tool checks the scope, spends the write budget and keeps the
 * idempotency key around it; a refusal comes back with the code of its kind,
 * invalid_argument for a value and the reason otherwise.
 */
#[Exclude]
final readonly class OperationTool implements WriteTool, StaffOnlyTool
{
    public function __construct(private OperationDefinition $definition, private OperationRunner $runner, private ?CustomFieldSchema $fields = null)
    {
    }

    public function name(): string
    {
        return $this->definition->operation->tool;
    }

    /**
     * The input class of the operation, which tells the module it belongs to.
     *
     * @return class-string
     */
    public function input(): string
    {
        return $this->definition->input;
    }

    public function title(): string
    {
        return $this->definition->operation->title;
    }

    public function scope(): string
    {
        return $this->definition->operation->scope;
    }

    public function description(): string
    {
        return $this->definition->operation->description;
    }

    public function inputSchema(): array
    {
        $fields = $this->fields;

        return InputSchema::of($this->definition->fields, $fields instanceof CustomFieldSchema ? static fn (string $record): array => $fields->of($record, true) : null);
    }

    public function staffOnly(): bool
    {
        return $this->definition->operation->staffOnly;
    }

    public function isDestructive(): bool
    {
        return $this->definition->operation->destructive;
    }

    /**
     * Whether a call without an idempotency_key is refused (since module API 3.15).
     */
    public function requiresIdempotencyKey(): bool
    {
        return $this->definition->operation->requiresIdempotencyKey;
    }

    public function call(array $arguments): ToolOutput
    {
        try {
            $output = $this->runner->run($this->definition, $arguments);
        } catch (Refused $refused) {
            throw ToolRefusal::of($refused);
        }

        return new ToolOutput($output->data, $output->summary);
    }
}
