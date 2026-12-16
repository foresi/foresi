<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Party\Integration\Contacts;

use Foresi\Party\Application\View\ContactLists;
use Foresi\Shared\Application\View\ListDefinition;
use Foresi\Tests\Shared\Support\ScreenAddress;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The quick filters each list of the module pins by default, in their order: what every view
 * that keeps none of its own shows under its tabs.
 */
final class ListQuickFiltersTest extends KernelTestCase
{
    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function lists(): iterable
    {
        yield 'contacts' => ['contacts', ['roles', 'kind']];
    }

    /**
     * @param list<string> $pinned
     */
    #[DataProvider('lists')]
    public function testEachListPinsItsQuickFiltersInOrder(string $list, array $pinned): void
    {
        if (\in_array($this->dataName(), ['contacts'], true)) {
            // Its pins or its filter name a field of the data sources of the screens.
            ScreenAddress::listFieldsNeeded();
        }
        self::assertSame($pinned, $this->list($list)->pinned);
    }

    private function list(string $list): ListDefinition
    {
        return match ($list) {
            'contacts' => self::getContainer()->get(ContactLists::class)->list(),
            default => throw new \LogicException($list),
        };
    }
}
