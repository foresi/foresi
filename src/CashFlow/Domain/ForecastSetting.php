<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\CashFlow\Domain;

use Doctrine\ORM\Mapping as ORM;
use Foresi\Audit\Domain\Audited;
use Foresi\CashFlow\Contract\UnbilledTimeDefault;
use Foresi\Shared\Domain\Id;

/**
 * The forecast settings of the firm of the instance: when unbilled time is
 * assumed to be invoiced if its project gives no day. Without a row, none.
 */
#[ORM\Entity]
#[ORM\Table(name: 'cash_flow_setting')]
#[ORM\UniqueConstraint(name: 'uniq_cash_flow_setting_one_row', columns: ['one_row'])]
class ForecastSetting implements Audited
{
    #[ORM\Id]
    #[ORM\Column(type: 'guid')]
    private string $id;

    /**
     * Always true: with its unique index (and a check on PostgreSQL) the table holds
     * at most one row, the settings of the instance's one firm (ADR 0039).
     */
    #[ORM\Column(name: 'one_row', type: 'boolean', options: ['default' => true])]
    private bool $oneRow = true;

    #[ORM\Column(name: 'unbilled_time_default', type: 'string', length: 16, enumType: UnbilledTimeDefault::class, options: ['default' => 'none'])]
    private UnbilledTimeDefault $unbilledTimeDefault = UnbilledTimeDefault::None;

    public function __construct()
    {
        $this->id = Id::generate();
    }

    public function id(): string
    {
        return $this->id;
    }

    public function unbilledTimeDefault(): UnbilledTimeDefault
    {
        return $this->unbilledTimeDefault;
    }

    public function defaultUnbilledTimeTo(UnbilledTimeDefault $default): void
    {
        $this->unbilledTimeDefault = $default;
    }
}
