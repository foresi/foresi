<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Identity\Application\View;

use Foresi\Shared\Application\View\DefaultView;
use Foresi\Shared\Application\View\Field;
use Foresi\Shared\Application\View\FieldType;
use Foresi\Shared\Application\View\ListDefinition;
use Foresi\Shared\Application\View\ListDefinitionSource;
use Foresi\Shared\Application\View\ListFields;

/**
 * The sign-in providers on Settings → Sign-in providers as a list with views
 * (docs/design/list-pages.md, rule 8), and a person's linked accounts on
 * Profile → Linked accounts. Each ships one view, All.
 */
final class SignInProviderLists implements ListDefinitionSource
{
    public const string KEY = 'identity.sign_in_providers';
    public const string LINKED_KEY = 'identity.linked_accounts';
    public const string NAME = 'name';
    public const string ENABLED = 'enabled';
    public const string PROVIDER = 'provider';
    public const string ACCOUNT = 'account';

    private ?ListDefinition $list = null;
    private ?ListDefinition $linked = null;

    public function __construct(private readonly ListFields $fields)
    {
    }

    public function lists(): iterable
    {
        yield $this->list();
        yield $this->linked();
    }

    public function list(): ListDefinition
    {
        return $this->list ??= new ListDefinition(self::KEY, $this->fields->of(self::KEY, [
            new Field(self::NAME, FieldType::Text, 'providers.column.name'),
            new Field(self::ENABLED, FieldType::Boolean, 'providers.column.enabled'),
        ]), [new DefaultView(ListDefinition::ALL, 'providers.tab.all', showCount: false, position: 0)]);
    }

    public function linked(): ListDefinition
    {
        return $this->linked ??= new ListDefinition(self::LINKED_KEY, $this->fields->of(self::LINKED_KEY, [
            new Field(self::PROVIDER, FieldType::Text, 'linked_accounts.column.provider'),
            new Field(self::ACCOUNT, FieldType::Text, 'linked_accounts.column.account'),
        ]), [new DefaultView(ListDefinition::ALL, 'linked_accounts.tab.all', showCount: false, position: 0)]);
    }
}
