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
 * The person's passkeys on Profile → Passkeys as a list with views
 * (docs/design/list-pages.md, rule 8). Its one shipped view is All.
 */
final class PasskeyLists implements ListDefinitionSource
{
    public const string KEY = 'identity.passkeys';
    public const string NAME = 'name';
    public const string SYNCED = 'synced';

    private ?ListDefinition $list = null;

    public function __construct(private readonly ListFields $fields)
    {
    }

    public function lists(): iterable
    {
        yield $this->list();
    }

    public function list(): ListDefinition
    {
        return $this->list ??= new ListDefinition(self::KEY, $this->fields->of(self::KEY, [
            new Field(self::NAME, FieldType::Text, 'passkeys.column.name'),
            new Field(self::SYNCED, FieldType::Boolean, 'passkeys.field.synced'),
        ]), [new DefaultView(ListDefinition::ALL, 'passkeys.tab.all', showCount: false, position: 0)]);
    }
}
