<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Identity\Application\View;

use Foresi\Identity\Application\View\SignInProviderLists;
use Foresi\Shared\Application\View\ListFields;
use Foresi\Shared\Application\View\ListDefinition;
use Foresi\Shared\Application\View\FieldType;
use PHPUnit\Framework\TestCase;

/**
 * The lists of sign-in providers and of a person's linked accounts, with their fields and views.
 */
final class SignInProviderListsTest extends TestCase
{
    public function testItShipsTheTwoListsInOrder(): void
    {
        self::assertSame(['identity.sign_in_providers', 'identity.linked_accounts'], array_map(static fn (ListDefinition $list): string => $list->key, [...$this->lists()->lists()]));
    }

    public function testProvidersAreFilteredByNameAndWhetherTheyAreOn(): void
    {
        $fields = $this->lists()->list()->fields;

        self::assertSame(['name', 'enabled'], array_keys($fields));
        self::assertSame([FieldType::Text, 'providers.column.name'], [$fields['name']->type, $fields['name']->label]);
        self::assertSame([FieldType::Boolean, 'providers.column.enabled'], [$fields['enabled']->type, $fields['enabled']->label]);
    }

    public function testLinkedAccountsAreFilteredByProviderAndAccount(): void
    {
        $fields = $this->lists()->linked()->fields;

        self::assertSame(['provider', 'account'], array_keys($fields));
        self::assertSame([FieldType::Text, 'linked_accounts.column.provider'], [$fields['provider']->type, $fields['provider']->label]);
        self::assertSame([FieldType::Text, 'linked_accounts.column.account'], [$fields['account']->type, $fields['account']->label]);
    }

    public function testEachListShipsTheAllViewWithoutACountAndIsBuiltOnce(): void
    {
        $lists = $this->lists();
        foreach ([[$lists->list(...), 'providers.tab.all'], [$lists->linked(...), 'linked_accounts.tab.all']] as [$list, $name]) {
            self::assertCount(1, $list()->defaults);
            $view = $list()->defaults[0];
            self::assertSame(['all', $name, false, 0], [$view->slug, $view->name, $view->showCount, $view->position]);
            self::assertSame($list(), $list());
        }
    }

    private function lists(): SignInProviderLists
    {
        return new SignInProviderLists(new ListFields([]));
    }
}
