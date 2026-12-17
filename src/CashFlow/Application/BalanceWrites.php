<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\CashFlow\Application;

use Foresi\CashFlow\Contract\ExpectedDateKeeper;
use Foresi\CashFlow\Contract\UnbilledTimeDefault;
use Foresi\CashFlow\Domain\Checkpoint;
use Foresi\CashFlow\Domain\ExpectedDate;
use Foresi\CashFlow\Domain\ForecastSetting;
use Foresi\CashFlow\Domain\MinimumBalance;
use Foresi\Instance\Application\InstanceClock;
use Foresi\Shared\Application\TransactionalWork;
use Foresi\Shared\Domain\Currency;

/**
 * The balance side of the cash flow over the API and MCP (ADR 0032): bank
 * balance checkpoints, the expected day of a document and the minimum balance
 * of a firm. Only the owners and members of the organisation write.
 */
final readonly class BalanceWrites
{
    public function __construct(
        private CashFlowAccess $access,
        private CashFlowStore $store,
        private TransactionalWork $transaction,
        private InstanceClock $instanceClock,
        private RecordBalanceCheckpoint $checkpoints,
        /** @var iterable<ExpectedDateKeeper> */
        private iterable $keepers = [],
    ) {
    }

    /**
     * @throws CashFlowRefused
     */
    public function checkpoint(RecordCheckpointInput $input): Checkpoint
    {
        $this->access->denyUnlessStaff();

        return $this->transaction->run(function () use ($input): Checkpoint {
            $account = $this->access->account($input->bankAccountId);
            $on = PlannedItemRules::day($input->on, $this->instanceClock->timezone(), 'on');
            if ($on > $this->instanceClock->today()) {
                throw CashFlowRefused::invalid('date_in_future', 'on', 'A balance is recorded for today or a day before; the forecast projects the days after it.');
            }
            $amount = PlannedItemRules::money($input->amount, $account->currency(), 'amount');

            return $this->checkpoints->store($account, $on, $amount);
        });
    }

    /**
     * @throws CashFlowRefused
     */
    public function expect(SetExpectedDateInput $input): ExpectedDate
    {
        $this->access->denyUnlessStaff();
        [$type, $id] = $this->subject($input->subjectType, $input->subjectId);
        $on = PlannedItemRules::day($input->expectedOn, $this->instanceClock->timezone(), 'expectedOn');
        $keeper = $this->keeper($type);
        if ($keeper instanceof ExpectedDateKeeper) {
            $keeper->expect($id, $on);

            // Kept by its module, not here: the answer only tells the day, never stored as such.
            return new ExpectedDate($type, $id, $on);
        }

        return $this->transaction->run(function () use ($type, $id, $on): ExpectedDate {
            $expected = $this->store->expectedDate($type, $id);
            if ($expected instanceof ExpectedDate) {
                $expected->moveTo($on);
            } else {
                $expected = new ExpectedDate($type, $id, $on);
                $this->store->add($expected);
            }

            return $expected;
        });
    }

    /**
     * @return array{string, string} the subject's type and id, as they were cleared
     *
     * @throws CashFlowRefused
     */
    public function clearExpected(ClearExpectedDateInput $input): array
    {
        $this->access->denyUnlessStaff();
        [$type, $id] = $this->subject($input->subjectType, $input->subjectId);
        $keeper = $this->keeper($type);
        if ($keeper instanceof ExpectedDateKeeper) {
            $keeper->clear($id);

            return [$type, $id];
        }
        $this->transaction->run(function () use ($type, $id): void {
            $expected = $this->store->expectedDate($type, $id);
            if ($expected instanceof ExpectedDate) {
                $this->store->remove($expected);
            }
        });

        return [$type, $id];
    }

    /**
     * @throws CashFlowRefused
     */
    public function minimum(SetMinimumBalanceInput $input): ?MinimumBalance
    {
        $this->access->denyUnlessStaff();
        $amount = null === $input->amount ? null : PlannedItemRules::money($input->amount, Currency::of('CZK'), 'amount');

        return $this->transaction->run(function () use ($amount): ?MinimumBalance {
            $minimum = $this->store->minimumBalance();
            if (!$amount instanceof \Foresi\Shared\Domain\Money) {
                if ($minimum instanceof MinimumBalance) {
                    $this->store->remove($minimum);
                }

                return null;
            }
            if ($minimum instanceof MinimumBalance) {
                $minimum->change($amount);
            } else {
                $minimum = new MinimumBalance($amount);
                $this->store->add($minimum);
            }

            return $minimum;
        });
    }

    /**
     * @throws CashFlowRefused
     */
    public function unbilledTimeDefault(SetUnbilledTimeDefaultInput $input): UnbilledTimeDefault
    {
        $this->access->denyUnlessStaff();
        $default = UnbilledTimeDefault::tryFrom(trim($input->unbilledTimeDefault))
            ?? throw CashFlowRefused::invalid('unbilled_time_default_invalid', 'unbilledTimeDefault', 'The rule is none or end_of_month.');

        return $this->transaction->run(function () use ($default): UnbilledTimeDefault {
            $setting = $this->store->forecastSetting();
            if (!$setting instanceof ForecastSetting) {
                $setting = new ForecastSetting();
                $this->store->add($setting);
            }
            $setting->defaultUnbilledTimeTo($default);

            return $default;
        });
    }

    /**
     * The module that keeps the expected day of a subject type itself, if one does.
     */
    private function keeper(string $type): ?ExpectedDateKeeper
    {
        foreach ($this->keepers as $keeper) {
            if ($keeper->subjectType() === $type) {
                return $keeper;
            }
        }

        return null;
    }

    /**
     * @return array{string, string}
     *
     * @throws CashFlowRefused
     */
    private function subject(string $type, string $id): array
    {
        $type = trim($type);
        $id = trim($id);
        if (1 !== preg_match('/^[a-z][a-z0-9_]{0,39}\z/', $type)) {
            throw CashFlowRefused::invalid('subject_type_invalid', 'subjectType', 'A subject type is lower snake case, such as "invoice", as a forecast item names it.');
        }
        if ('' === $id || \strlen($id) > ExpectedDate::MAX_SUBJECT_ID) {
            throw CashFlowRefused::invalid('subject_id_invalid', 'subjectId', \sprintf('A subject id has 1 to %d characters.', ExpectedDate::MAX_SUBJECT_ID));
        }

        return [$type, $id];
    }
}
