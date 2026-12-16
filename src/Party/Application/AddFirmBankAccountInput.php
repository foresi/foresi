<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Party\Application;

use Foresi\Party\Domain\FirmBankAccount;
use Foresi\Shared\Contract\Operation\Field;
use Foresi\Shared\Contract\Operation\Operation;

/**
 * Adds a bank account of the firm, as the bank settings page does. Only the
 * first account becomes primary: a later one never does here, so a call cannot
 * move where the customers of later invoices pay. REST only: the account decides
 * where customers pay, so it is not an agent's tool (ADR 0032). Changing,
 * making primary, archiving and restoring stay on the page.
 */
#[Operation(
    name: 'party.firm.bank_account.add',
    method: 'POST',
    path: '/api/v1/firm/bank-accounts',
    tool: 'foresi_add_firm_bank_account',
    scope: 'firm_bank_accounts:write',
    title: 'Add a bank account of the firm',
    description: 'Adds a bank account of the firm, where its customers pay. The first account of the firm becomes its primary one, which new invoices name when they name no other; a later one is never made primary here, so it is used only by an invoice that names its IBAN in bank_account. '
        .'account is an IBAN, or a domestic account number of the firm\'s country such as "19-2000145399/0800"; it is stored as an IBAN. An account the firm has already, also an archived one, is refused with duplicate and existing_id. '
        .'Changing, making primary, archiving and restoring an account are done on the bank settings page. Only the owner of the organisation may do this.',
    status: 201,
    response: 'FirmBankAccount',
    staffOnly: true,
    mcp: false,
)]
final readonly class AddFirmBankAccountInput
{
    public function __construct(
        #[Field('The account: an IBAN such as "CZ6508000000192000145399", or a domestic account number of the firm\'s country such as "19-2000145399/0800".', maxLength: 50)]
        public string $account,
        #[Field('The currency of the account, an ISO 4217 code such as CZK (GET /api/v1/currencies lists them).', pattern: Field::CURRENCY)]
        public string $currency,
        #[Field('A name for people, such as "Main"; empty when left out.', maxLength: FirmBankAccount::MAX_LABEL_LENGTH)]
        public string $label = '',
    ) {
    }
}
