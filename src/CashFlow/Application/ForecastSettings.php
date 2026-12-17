<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\CashFlow\Application;

use Foresi\CashFlow\Contract\CashFlowSettings;
use Foresi\CashFlow\Contract\UnbilledTimeDefault;
use Foresi\CashFlow\Domain\ForecastSetting;

/**
 * The forecast settings of the firm as the sources read them.
 */
final readonly class ForecastSettings implements CashFlowSettings
{
    public function __construct(private CashFlowStore $store)
    {
    }

    public function unbilledTimeDefault(): UnbilledTimeDefault
    {
        $setting = $this->store->forecastSetting();

        return $setting instanceof ForecastSetting ? $setting->unbilledTimeDefault() : UnbilledTimeDefault::None;
    }
}
