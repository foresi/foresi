<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Contacts\Integration\Ui\Column;

use Foresi\Contacts\Infrastructure\Column\ContactPersonRow;
use Foresi\Contacts\Infrastructure\Column\PartyAddressRow;
use Foresi\Contacts\Infrastructure\Column\PartyBankAccountRow;
use Foresi\Party\Application\View\ContactPartLists;
use Foresi\Shared\Domain\View\AttributeType;
use Foresi\Ui\Contract\Attribute;
use Foresi\Ui\Contract\DataSource;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The columns of a contact's own tables, those its tabs always showed: of the contact persons
 * the name, the position and the primary one; of the addresses the type, the label and the
 * address; of the bank accounts the IBAN, the BIC, the label and the primary one.
 */
final readonly class ContactPartColumns implements DataSource
{
    public function __construct(private TranslatorInterface $translator)
    {
    }

    public function attributes(string $list): iterable
    {
        $label = static fn (string $key): string => 'party.column.'.$key;
        $primary = fn (bool $primary): string => $primary ? $this->translator->trans('contacts.primary') : '';
        $badge = fn (bool $primary): array|string => $primary ? ['text' => $this->translator->trans('contacts.primary'), 'tone' => 'green'] : '';

        return match ($list) {
            ContactPartLists::CONTACT_PEOPLE => [
                new Attribute('name', $label('name'), AttributeType::Text, static fn (ContactPersonRow $row): string => $row->name, defaultVisible: true, defaultPosition: 10, cell: static fn (ContactPersonRow $row): string => $row->name, locked: true, truncate: true),
                new Attribute('position', $label('position'), AttributeType::Text, static fn (ContactPersonRow $row): string => $row->position, defaultVisible: true, defaultPosition: 20, cell: static fn (ContactPersonRow $row): string => $row->position),
                new Attribute('primary', $label('primary'), AttributeType::Text, static fn (ContactPersonRow $row): string => $primary($row->primary), defaultVisible: true, defaultPosition: 30, cell: static fn (ContactPersonRow $row): array|string => $badge($row->primary), phone: false),
            ],
            ContactPartLists::ADDRESSES => [
                new Attribute('type', $label('type'), AttributeType::Text, static fn (PartyAddressRow $row): string => $row->typeLabel, defaultVisible: true, defaultPosition: 10, cell: static fn (PartyAddressRow $row): string => $row->typeLabel, locked: true),
                new Attribute('label', $label('label'), AttributeType::Text, static fn (PartyAddressRow $row): string => $row->label, defaultVisible: true, defaultPosition: 20, cell: static fn (PartyAddressRow $row): string => $row->label, phone: false),
                new Attribute('address', $label('address'), AttributeType::Text, static fn (PartyAddressRow $row): string => $row->address, defaultVisible: true, defaultPosition: 30, cell: static fn (PartyAddressRow $row): string => $row->address, truncate: true),
            ],
            ContactPartLists::BANK_ACCOUNTS => [
                new Attribute('iban', $label('iban'), AttributeType::Text, static fn (PartyBankAccountRow $row): string => $row->iban, defaultVisible: true, defaultPosition: 10, cell: static fn (PartyBankAccountRow $row): string => $row->iban, locked: true),
                new Attribute('bic', $label('bic'), AttributeType::Text, static fn (PartyBankAccountRow $row): string => $row->bic, defaultVisible: true, defaultPosition: 20, cell: static fn (PartyBankAccountRow $row): string => $row->bic, phone: false),
                new Attribute('label', $label('label'), AttributeType::Text, static fn (PartyBankAccountRow $row): string => $row->label, defaultVisible: true, defaultPosition: 30, cell: static fn (PartyBankAccountRow $row): string => $row->label),
                new Attribute('primary', $label('primary'), AttributeType::Text, static fn (PartyBankAccountRow $row): string => $primary($row->primary), defaultVisible: true, defaultPosition: 40, cell: static fn (PartyBankAccountRow $row): array|string => $badge($row->primary), phone: false),
            ],
            default => [],
        };
    }
}
