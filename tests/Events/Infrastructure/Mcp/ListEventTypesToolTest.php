<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Events\Infrastructure\Mcp;

use Foresi\Events\Infrastructure\Catalogue\EventCatalogue;
use Foresi\Events\Infrastructure\Catalogue\EventType;
use Foresi\Events\Infrastructure\Mcp\ListEventTypesTool;
use Foresi\Tests\Shared\Infrastructure\Mcp\ReadToolTestCase;

/**
 * foresi_list_event_types lists the contract events of the modules the caller may read.
 */
final class ListEventTypesToolTest extends ReadToolTestCase
{
    public function testItDescribesItselfWithoutArguments(): void
    {
        $tool = $this->tool(ListEventTypesTool::class);

        self::assertSame('foresi_list_event_types', $tool->name());
        self::assertSame('List event types', $tool->title());
        self::assertStringStartsWith('Lists the kinds of domain event', $tool->description());
        self::assertEquals(['type' => 'object', 'properties' => new \stdClass(), 'additionalProperties' => false], $tool->inputSchema());
    }

    public function testItListsTheTypesOfTheReadableModules(): void
    {
        $output = $this->call(ListEventTypesTool::class);

        $items = $output->data['items'];
        self::assertIsArray($items);
        // The owner reads every module that has events: the catalogue of what is installed.
        $names = array_map(static fn (EventType $type): string => $type->name, self::getContainer()->get(EventCatalogue::class)->all());
        self::assertContains('party.firm.vat_status_changed', $names);
        // The taxes and contributions and the privacy requests are the owner's only, so a member does not read their events.
        $names = array_values(array_filter($names, static fn (string $name): bool => !str_starts_with($name, 'taxes-and-contributions.') && !str_starts_with($name, 'privacy.')));
        self::assertSame(\sprintf('%d event types.', \count($names)), $output->summary);
        self::assertSame($names, array_column($items, 'name'));
        $changed = array_search('party.firm.vat_status_changed', $names, true);
        self::assertSame(['name' => 'party.firm.vat_status_changed', 'version' => 1, 'module' => 'party', 'subject_type' => 'firm', 'fields' => ['what', 'status', 'period_length', 'valid_from']], $items[$changed]);
    }

    public function testAGuestSeesNoTypes(): void
    {
        $output = $this->call(ListEventTypesTool::class, [], $this->guest());

        self::assertSame(['items' => []], $output->data);
        self::assertSame('0 event types.', $output->summary);
    }
}
