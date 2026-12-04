<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Party\Application;

use Foresi\Shared\Contract\Operation\Field;
use Foresi\Shared\Contract\Operation\Operation;

/**
 * The first-run setup of the one firm of the instance (ADR 0039), as the firm
 * settings page does it. REST only: who the firm is decides every document it
 * issues, so it is not an agent's tool (ADR 0032).
 */
#[Operation(
    name: 'party.firm.create',
    method: 'POST',
    path: '/api/v1/firm',
    tool: 'foresi_create_firm',
    scope: 'firm:write',
    title: 'Set up the firm',
    description: 'Sets up the one firm of the instance, the company that issues its documents: nothing is issued before it exists. An instance holds one firm, so a second setup is refused with firm_exists; change it with PATCH /api/v1/firm. '
        .'A registered VAT payer and an identified person need a vat_id; a registered payer files by the month unless vat_period_length is quarter. vat_valid_from is the first day of that VAT status, and later statuses are added with POST /api/v1/firm/vat-statuses. '
        .'Invoices need register_entry, the entry in the commercial or trade register printed on them. The logo and the stamp are set on the firm settings page. Only the owner of the organisation may do this.',
    status: 201,
    response: 'Firm',
    staffOnly: true,
    mcp: false,
)]
final readonly class CreateFirmInput
{
    public function __construct(
        #[Field('The registered name, such as "Example s.r.o.".', maxLength: FirmRules::LIMITS['name'])]
        public string $name,
        #[Field('The country of the registration number, an ISO 3166-1 alpha-2 code such as "CZ".', maxLength: 2)]
        public string $registrationCountry,
        #[Field('The registration number in that country, such as "12345678"; checked by the country\'s rules.', maxLength: 32)]
        public string $registrationNumber,
        #[Field('The VAT status from vat_valid_from on.', enum: ['registered', 'not_registered', 'identified_person'])]
        public string $vatStatus,
        #[Field('The street and number.', maxLength: FirmRules::LIMITS['street'])]
        public string $street,
        #[Field('The city.', maxLength: FirmRules::LIMITS['city'])]
        public string $city,
        #[Field('The postal code.', maxLength: FirmRules::LIMITS['postalCode'])]
        public string $postalCode,
        #[Field('The country of the address, an ISO 3166-1 alpha-2 code such as "CZ".', maxLength: 2)]
        public string $countryCode,
        #[Field('The VAT ID, such as "CZ12345678"; required for registered and identified_person.', maxLength: 14)]
        public ?string $vatId = null,
        #[Field('The length of a VAT period of a registered payer: month when left out; only for registered.', enum: ['month', 'quarter'])]
        public ?string $vatPeriodLength = null,
        #[Field('The first day the VAT status holds, in ISO 8601, such as "2026-11-12"; from the start when left out.', format: 'date')]
        public ?string $vatValidFrom = null,
        #[Field('The entry in the commercial or trade register, printed on invoices, such as "Registered at the Example Court, file C 1". Invoices need it.', maxLength: FirmRules::MAX_REGISTER_ENTRY)]
        public string $registerEntry = '',
    ) {
    }
}
