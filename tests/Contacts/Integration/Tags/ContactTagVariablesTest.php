<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Contacts\Integration\Tags;

use Foresi\Contacts\Integration\DocumentTemplates\ClientVariables;
use Foresi\DocumentTemplates\Contract\RecordLink;
use Foresi\DocumentTemplates\Contract\VariableDefinition;
use Foresi\Tests\Support\Rebuilt;

/**
 * The tags of the client in a document template (spec 36.18): {{ client.tags }} holds a
 * row with the name of each, by name, and is no variable where Tags is not installed.
 */
final class ContactTagVariablesTest extends ContactTagsTestCase
{
    public function testTheTagsOfTheClientAreRowsOfTheirNames(): void
    {
        $id = $this->contact('Example Client');
        $this->tagContact($id, [$this->tag('VIP'), $this->tag('Key account')]);
        $this->em->clear();

        $definition = $this->definition($this->variables(), 'tags');
        self::assertInstanceOf(VariableDefinition::class, $definition);
        self::assertSame('Štítky klienta podle názvu (name)', $definition->label);
        self::assertSame([['name' => 'Key account'], ['name' => 'VIP']], $definition->example);
        $other = $this->contact('Other Client');
        self::assertSame([['name' => 'Key account'], ['name' => 'VIP']], $this->as(fn (): ?array => $this->variables()->values([new RecordLink('contact', $id)]))['tags'] ?? null);
        self::assertSame([], $this->as(fn (): ?array => $this->variables()->values([new RecordLink('contact', $other)]))['tags'] ?? null);
    }

    public function testWithoutTheTagsModuleThereIsNoSuchVariable(): void
    {
        $variables = Rebuilt::with($this->variables(), 'tags', null);

        self::assertNull($this->definition($variables, 'tags'));
        $id = $this->contact('Example Client');
        self::assertArrayNotHasKey('tags', $this->as(static fn (): ?array => $variables->values([new RecordLink('contact', $id)])) ?? []);
    }

    private function variables(): ClientVariables
    {
        return self::getContainer()->get(ClientVariables::class);
    }

    private function definition(ClientVariables $variables, string $name): ?VariableDefinition
    {
        return array_find($variables->definitions(), static fn (VariableDefinition $definition): bool => $name === $definition->name);
    }
}
