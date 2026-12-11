<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Party\Infrastructure\Api\Operation;

use Foresi\Party\Application\AddFirmBankAccountInput;
use Foresi\Party\Application\FirmRefused;
use Foresi\Party\Application\ManageFirmBankAccounts;
use Foresi\Party\Application\NoFirmYet;
use Foresi\Party\Infrastructure\Api\FirmBankAccountApiController;
use Foresi\Party\Infrastructure\Api\FirmBankAccountJson;
use Foresi\Shared\Contract\Operation\OperationHandler;
use Foresi\Shared\Contract\Operation\OperationOutput;

final readonly class AddFirmBankAccountHandler implements OperationHandler
{
    public function __construct(private ManageFirmBankAccounts $accounts)
    {
    }

    public static function input(): string
    {
        return AddFirmBankAccountInput::class;
    }

    public function handle(object $input): OperationOutput
    {
        \assert($input instanceof AddFirmBankAccountInput);
        try {
            // Never primary here: only the first account of the firm becomes it.
            $account = $this->accounts->open($input->account, $input->currency, $input->label, false);
        } catch (NoFirmYet) {
            throw FirmRefused::notSetUp();
        }

        $summary = $account->isPrimary()
            ? \sprintf('The account %s is added as the primary account of the firm.', $account->iban())
            : \sprintf('The account %s is added; the primary account stays.', $account->iban());

        return new OperationOutput(FirmBankAccountJson::detail($account), $summary, FirmBankAccountApiController::PATH.'/'.$account->id());
    }
}
