<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Party\Application;

use Foresi\Shared\Contract\Operation\Field;
use Foresi\Shared\Contract\Operation\Omitted;
use Foresi\Shared\Contract\Operation\Operation;

/**
 * A change of the firm's own values, as the firm settings page makes it: a field
 * left out keeps its value. Its VAT statuses change with their own operations.
 * REST only, as the setup (CreateFirmInput).
 */
#[Operation(
    name: 'party.firm.update',
    method: 'PATCH',
    path: '/api/v1/firm',
    tool: 'foresi_update_firm',
    scope: 'firm:write',
    title: 'Change the firm',
    description: 'Changes the name, the registration, the VAT ID, the register entry or the address of the firm and keeps what is not sent. Documents issued before keep the firm as it was then. '
        .'The VAT status is not changed here: add a status from a day with POST /api/v1/firm/vat-statuses. A VAT ID is kept while the status of today needs one (vat_id_missing). Only the owner of the organisation may do this.',
    response: 'Firm',
    staffOnly: true,
    mcp: false,
)]
final readonly class UpdateFirmInput
{
    public function __construct(
        #[Field('The registered name.', maxLength: FirmRules::LIMITS['name'])]
        public string|Omitted $name = new Omitted(),
        #[Field('The country of the registration number, an ISO 3166-1 alpha-2 code such as "CZ".', maxLength: 2)]
        public string|Omitted $registrationCountry = new Omitted(),
        #[Field('The registration number in that country; checked by the country\'s rules.', maxLength: 32)]
        public string|Omitted $registrationNumber = new Omitted(),
        #[Field('The VAT ID, such as "CZ12345678"; null removes it.', maxLength: 14)]
        public string|Omitted|null $vatId = new Omitted(),
        #[Field('The entry in the commercial or trade register, printed on invoices; an empty string removes it.', maxLength: FirmRules::MAX_REGISTER_ENTRY)]
        public string|Omitted $registerEntry = new Omitted(),
        #[Field('The street and number.', maxLength: FirmRules::LIMITS['street'])]
        public string|Omitted $street = new Omitted(),
        #[Field('The city.', maxLength: FirmRules::LIMITS['city'])]
        public string|Omitted $city = new Omitted(),
        #[Field('The postal code.', maxLength: FirmRules::LIMITS['postalCode'])]
        public string|Omitted $postalCode = new Omitted(),
        #[Field('The country of the address, an ISO 3166-1 alpha-2 code such as "CZ".', maxLength: 2)]
        public string|Omitted $countryCode = new Omitted(),
    ) {
    }
}
