<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Shared\Infrastructure\Mcp;

use Foresi\Shared\Contract\Mcp\ServerInstructions;
use Foresi\Shared\Domain\Module\ModuleGraph;
use Foresi\Shared\Domain\Module\ModuleId;
use Mcp\Server\Builder;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * The instructions of the MCP server: the paragraphs of the installed modules,
 * Shared's first, then in dependency order (ADR 0052). A paragraph belongs to
 * the module its class is of; of the longest namespace, should one module's sit
 * in another's. Paragraphs of no installed module, such as the application's
 * own, come last.
 */
final readonly class McpInstructions
{
    private const string SHARED = 'shared';

    /**
     * @param iterable<ServerInstructions> $paragraphs
     */
    public function __construct(
        #[AutowireIterator(ServerInstructions::TAG)]
        private iterable $paragraphs,
        private ModuleGraph $modules,
    ) {
    }

    /**
     * The configurator of the SDK's builder, which McpInstructionsPass sets: the
     * session and the stateless handshake both answer the builder's instructions.
     */
    public function configure(Builder $builder): void
    {
        $builder->setInstructions($this->text());
    }

    public function text(): string
    {
        $rank = array_flip(array_map(static fn (ModuleId $id): string => $id->value, $this->modules->dependencyOrder()));
        $rank[self::SHARED] = -1;

        $paragraphs = [...$this->paragraphs];
        usort($paragraphs, fn (ServerInstructions $a, ServerInstructions $b): int => [$this->rank($a, $rank), $a::class] <=> [$this->rank($b, $rank), $b::class]);

        return implode("\n\n", array_map(static fn (ServerInstructions $paragraph): string => $paragraph->instructions(), $paragraphs));
    }

    /**
     * @param array<string, int> $rank
     */
    private function rank(ServerInstructions $paragraph, array $rank): int
    {
        $owner = null;
        foreach ($this->modules->all() as $module) {
            if ($module->owns($paragraph::class) && \strlen($module->namespace) > \strlen($owner->namespace ?? '')) {
                $owner = $module;
            }
        }

        return null === $owner ? \PHP_INT_MAX : $rank[$owner->id->value];
    }
}
