<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Country\Integration\Privacy\CzechRepublic;

use Foresi\Shared\Contract\Privacy\RetainedDocument;
use Foresi\Shared\Contract\Privacy\RetentionPeriod;
use Foresi\Shared\Contract\Privacy\RetentionRules;

/**
 * How long a Czech firm keeps the records a person cannot have erased:
 *
 * - A tax document is kept 10 years from the end of the tax period it falls
 *   in (zákon o DPH, ZDPH, Act 235/2004 Coll., § 35 (2)); an accounting
 *   record 5 years from the end of the accounting period (zákon o
 *   účetnictví, Act 563/1991 Coll., § 31 (2)); a tax record of a sole trader
 *   as long as the tax may be assessed, up to 10 years (daňový řád, Act
 *   280/2009 Coll., § 148).
 * - Every kind is kept the longest of these, 10 years, counted from the end
 *   of the calendar year of the record, which never ends before its tax
 *   period: the safe side for the firm until an adviser confirms a shorter
 *   period for a kind. A payer of VAT, a non-payer and a sole trader alike.
 */
final class CzechRetentionRules implements RetentionRules
{
    public const int YEARS = 10;

    public const string LEGAL_BASIS = 'Accounting and tax records (VAT Act § 35(2), Accounting Act § 31(2), Tax Code § 148)';

    public function country(): string
    {
        return 'CZ';
    }

    public function period(RetainedDocument $document): RetentionPeriod
    {
        return new RetentionPeriod(self::YEARS, self::LEGAL_BASIS);
    }
}
