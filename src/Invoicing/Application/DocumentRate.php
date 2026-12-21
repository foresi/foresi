<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Invoicing\Application;

use Foresi\Invoicing\Contract\IssueProblem;
use Foresi\Shared\Domain\Decimals;

/**
 * The rate of a document in another currency: one unit of it in the firm's currency.
 *
 * A correction takes the rate of the invoice it corrects (VAT Act §42(7)). A typed
 * rate wins otherwise and has no publication day. Without one, the firm's rate
 * source gives the rate of the rate day, the tax point of a tax document (§4(8)),
 * or the previous publication on a weekend, a holiday or before the day's fixing.
 */
final readonly class DocumentRate
{
    /** The places a rate keeps after the point, as on a received document. */
    public const int SCALE = 9;

    /** The longest typed rate: nine digits on both sides of the point. */
    public const int MAX_TYPED_LENGTH = 19;

    private const string FORMAT = '/^\d{1,9}(\.\d{1,9})?$/D';

    /**
     * @param string                  $rate        one unit of the currency in the firm's currency, such as "25.14"
     * @param \DateTimeImmutable|null $publishedOn the day the rate was published on; null for the firm's currency and a typed rate
     */
    public function __construct(public string $rate, public ?\DateTimeImmutable $publishedOn)
    {
    }

    public static function home(): self
    {
        return new self('1', null);
    }

    /**
     * A typed rate in its shortest form, or null when it is not a positive decimal
     * of at most nine places.
     */
    public static function typed(string $value): ?self
    {
        $value = trim(str_replace(',', '.', $value));
        if (1 !== preg_match(self::FORMAT, $value)) {
            return null;
        }

        return Decimals::isPositive($value) ? new self(Decimals::shortest($value), null) : null;
    }

    /**
     * A published rate per its quoted amount: the ČNB quotes some currencies per 100 or 1000 units.
     */
    public static function published(string $rate, int $amount, \DateTimeImmutable $publishedOn): self
    {
        return new self(Decimals::dividedBy($rate, $amount, self::SCALE), $publishedOn);
    }

    public static function invalid(): IssueProblem
    {
        return new IssueProblem('exchangeRate', 'invoice.problem.exchange_rate_invalid');
    }

    public static function unavailable(): IssueProblem
    {
        return new IssueProblem('exchangeRate', 'invoice.problem.exchange_rate_unavailable');
    }
}
