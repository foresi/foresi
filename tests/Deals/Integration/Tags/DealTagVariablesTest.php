<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Deals\Integration\Tags;

use Foresi\Deals\Application\Api\UpdateDealInput;
use Foresi\Deals\Integration\DocumentTemplates\DealVariables;
use Foresi\DocumentTemplates\Contract\RecordLink;
use Foresi\DocumentTemplates\Contract\VariableDefinition;
use Foresi\Tests\Deals\Support\SalesTestCase;
use Foresi\Tests\Support\Rebuilt;

/**
 * The tags of a deal in a document template (spec 36.18): {{ deal.tags }} holds a row
 * with the name of each, by name, and is no variable where Tags is not installed.
 */
final class DealTagVariablesTest extends SalesTestCase
{
    public function testTheTagsOfTheDealAreRowsOfTheirNames(): void
    {
        $deal = $this->deal()->id();
        $this->deals()->update(new UpdateDealInput($deal, tags: ['VIP', 'Key account']));

        $definition = $this->definition($this->variables(), 'tags');
        self::assertInstanceOf(VariableDefinition::class, $definition);
        self::assertSame('Štítky obchodu podle názvu (name)', $definition->label);
        self::assertSame([['name' => 'Renewal'], ['name' => 'Q1']], $definition->example);
        self::assertSame([['name' => 'Key account'], ['name' => 'VIP']], $this->variables()->values([new RecordLink('deal', $deal)])['tags'] ?? null);
    }

    public function testADealWithoutTagsHasNone(): void
    {
        self::assertSame([], $this->variables()->values([new RecordLink('deal', $this->deal()->id())])['tags'] ?? null);
    }

    public function testWithoutTheTagsModuleThereIsNoSuchVariable(): void
    {
        $variables = Rebuilt::with($this->variables(), 'tags', null);

        self::assertNull($this->definition($variables, 'tags'));
        self::assertArrayNotHasKey('tags', $variables->values([new RecordLink('deal', $this->deal()->id())]) ?? []);
    }

    private function variables(): DealVariables
    {
        return self::getContainer()->get(DealVariables::class);
    }

    private function definition(DealVariables $variables, string $name): ?VariableDefinition
    {
        return array_find($variables->definitions(), static fn (VariableDefinition $definition): bool => $name === $definition->name);
    }
}
