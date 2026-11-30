<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Party\Application\View;

use Foresi\Party\Domain\AddressType;
use Foresi\Shared\Application\View\DefaultView;
use Foresi\Shared\Application\View\Field;
use Foresi\Shared\Application\View\FieldType;
use Foresi\Shared\Application\View\ListDefinition;
use Foresi\Shared\Application\View\ListDefinitionSource;
use Foresi\Shared\Application\View\ListFields;

/**
 * The tables of a contact's own records on its tabs, each a list with views
 * (docs/design/list-pages.md, rules 8 and 10): its contact persons, its addresses and its bank
 * accounts. A list is the same on every contact; the contact is the context its rows are of,
 * no condition of a view. Each ships its All view.
 */
final class ContactPartLists implements ListDefinitionSource
{
    public const string CONTACT_PEOPLE = 'party.contact_people';
    public const string ADDRESSES = 'party.addresses';
    public const string BANK_ACCOUNTS = 'party.bank_accounts';

    public const string NAME = 'name';
    public const string POSITION = 'position';
    public const string PRIMARY = 'primary';
    public const string TYPE = 'type';
    public const string LABEL = 'label';
    public const string ADDRESS = 'address';
    public const string IBAN = 'iban';
    public const string BIC = 'bic';

    /** @var array<string, ListDefinition> */
    private array $lists = [];

    public function __construct(private readonly ListFields $fields)
    {
    }

    public function lists(): iterable
    {
        yield $this->contactPeople();
        yield $this->addresses();
        yield $this->bankAccounts();
    }

    public function contactPeople(): ListDefinition
    {
        return $this->lists[self::CONTACT_PEOPLE] ??= $this->list(self::CONTACT_PEOPLE, [
            new Field(self::NAME, FieldType::Text, 'party.column.name'),
            new Field(self::POSITION, FieldType::Text, 'party.column.position'),
            new Field(self::PRIMARY, FieldType::Boolean, 'party.column.primary'),
        ]);
    }

    public function addresses(): ListDefinition
    {
        $types = array_map(static fn (AddressType $type): string => $type->value, AddressType::cases());

        return $this->lists[self::ADDRESSES] ??= $this->list(self::ADDRESSES, [
            new Field(self::TYPE, FieldType::Enum, 'party.column.type', options: $types, optionLabels: array_combine($types, array_map(static fn (string $type): string => 'contacts.address_type.'.$type, $types))),
            new Field(self::LABEL, FieldType::Text, 'party.column.label'),
            new Field(self::ADDRESS, FieldType::Text, 'party.column.address'),
        ]);
    }

    public function bankAccounts(): ListDefinition
    {
        return $this->lists[self::BANK_ACCOUNTS] ??= $this->list(self::BANK_ACCOUNTS, [
            new Field(self::IBAN, FieldType::Text, 'party.column.iban'),
            new Field(self::BIC, FieldType::Text, 'party.column.bic'),
            new Field(self::LABEL, FieldType::Text, 'party.column.label'),
            new Field(self::PRIMARY, FieldType::Boolean, 'party.column.primary'),
        ]);
    }

    /**
     * @param list<Field> $fields
     */
    private function list(string $key, array $fields): ListDefinition
    {
        return new ListDefinition($key, $this->fields->of($key, $fields), [new DefaultView(ListDefinition::ALL, 'party.view.all', showCount: false, position: 0)]);
    }
}
