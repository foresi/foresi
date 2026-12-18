<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\CashFlow\Infrastructure\Api\Operation;

use Foresi\CashFlow\Application\BalanceWrites;
use Foresi\CashFlow\Application\CashFlowAccess;
use Foresi\CashFlow\Application\SetUnbilledTimeDefaultInput;
use Foresi\CashFlow\Contract\UnbilledTimeDefault;
use Foresi\CashFlow\Infrastructure\Api\CashFlowJson;
use Foresi\Shared\Contract\Operation\OperationHandler;
use Foresi\Shared\Contract\Operation\OperationOutput;

final readonly class SetUnbilledTimeDefaultHandler implements OperationHandler
{
    public function __construct(private BalanceWrites $writes, private CashFlowAccess $access)
    {
    }

    public static function input(): string
    {
        return SetUnbilledTimeDefaultInput::class;
    }

    public function handle(object $input): OperationOutput
    {
        \assert($input instanceof SetUnbilledTimeDefaultInput);
        $default = $this->writes->unbilledTimeDefault($input);

        return new OperationOutput(
            CashFlowJson::settings($this->access->firm()->id(), $default),
            UnbilledTimeDefault::EndOfMonth === $default
                ? 'Unbilled time of a project without its own day is counted as invoiced on the last day of the month.'
                : 'Unbilled time of a project without its own day stays undated.',
        );
    }
}
