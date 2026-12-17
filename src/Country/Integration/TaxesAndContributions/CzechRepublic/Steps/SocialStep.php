<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Country\Integration\TaxesAndContributions\CzechRepublic\Steps;

use Foresi\Country\Integration\TaxesAndContributions\CzechRepublic\Calculation;
use Foresi\Country\Integration\TaxesAndContributions\CzechRepublic\Czk;
use Foresi\Country\Integration\TaxesAndContributions\CzechRepublic\Month;
use Foresi\TaxesAndContributions\Contract\Step;

/**
 * Social insurance for the year as the annual overview settles it, by the
 * ČSSZ instructions to the overview of a sole trader (Přehled OSVČ), lines
 * 20 to 27:
 *
 * - The months are those of each activity outside the flat-rate tax, less
 *   those with a claim to a benefit of the owner's sickness insurance for the
 *   whole month (lines 21 and 22).
 * - The profit is split by those months: each activity has the average
 *   monthly profit times its months (lines 23 and 24), whenever the money came.
 * - A secondary activity takes part when its share reaches the decisive
 *   amount, less 1/12 of it, rounded up, for each month without it or with
 *   the whole-month claim; or in the months it is registered for voluntarily.
 * - Each part is 55 % of its share, at least the minimum base of each of its
 *   months, rounded up (lines 25 to 27): main months the settlement minimum,
 *   so 2026 counts 35 % of the average wage (Act 90/2026), secondary months
 *   11 %. A secondary activity that does not take part counts nothing.
 * - At most 48 average wages; times 29.2 %, rounded up.
 *
 * The instructions to line 27 name the profit of line 20, the whole year's,
 * for the minimum of a secondary activity; this takes its share by line 24,
 * flagged unverified in a year with both activities.
 */
final readonly class SocialStep implements PipelineStep
{
    public const string INSTRUCTIONS = 'ČSSZ instructions to the overview of a sole trader (Přehled OSVČ), lines 20 to 27';

    public function apply(Calculation $calculation): Step
    {
        $profit = $calculation->ordinaryProfit();
        $main = $calculation->monthsOf(Month::MAIN);
        $secondary = $calculation->monthsOf(Month::SECONDARY);
        $averageWage = $calculation->rule('average_wage');
        $share = $calculation->rule('social.profit_share');
        $rate = $calculation->rule('social.rate');
        $input = ['profit' => Czk::text($profit), 'main_months' => (string) \count($main), 'secondary_months' => (string) \count($secondary)];

        $mainCounted = $this->withoutBenefit($main);
        $secondaryCounted = $this->withoutBenefit($secondary);
        $benefit = \count($main) + \count($secondary) - \count($mainCounted) - \count($secondaryCounted);
        if ($benefit > 0) {
            $input['benefit_months'] = (string) $benefit;
        }
        $active = \count($mainCounted) + \count($secondaryCounted);
        $positive = max(0, $profit);
        $average = 0 === $active ? 0 : intdiv($positive, $active);
        $mainBase = 0 === $active ? 0 : intdiv($positive * \count($mainCounted), $active);
        $secondaryBase = 0 === $active ? 0 : intdiv($positive * \count($secondaryCounted), $active);
        $input += ['avg_monthly_base' => Czk::text($average), 'main_base' => Czk::text($mainBase), 'secondary_base' => Czk::text($secondaryBase)];

        $taking = [];
        if ([] !== $secondary) {
            $decisive = $calculation->rule('social.decisive_amount')->minor();
            $reduced = max(0, $decisive - Czk::fractionUp($decisive, 1, 12) * (12 - \count($secondaryCounted)));
            $reaches = [] !== $secondaryCounted && $secondaryBase >= $reduced;
            $taking = $reaches ? $secondaryCounted : $this->voluntary($secondaryCounted);
            $input += [
                'decisive_amount' => Czk::text($decisive),
                'reduced_decisive_amount' => Czk::text($reduced),
                'secondary_takes_part' => match (true) {
                    $reaches => 'yes',
                    [] !== $taking => 'voluntary',
                    default => 'no',
                },
            ];
        }
        if ([] !== $main && [] !== $secondary) {
            $calculation->flag(Calculation::UNVERIFIED_MIXED_YEAR_SECONDARY_SHARE);
        }

        if ([] === $mainCounted && [] === $taking) {
            $calculation->socialBase = 0;
            $calculation->social = 0;

            return new Step(Step::SOCIAL, $input, 'No month takes part in social insurance: no main activity, and a secondary activity below the decisive amount ('.self::INSTRUCTIONS.').', $rate->sourceUrl, Czk::text(0));
        }

        $takingBase = intdiv($positive * \count($taking), $active);
        $computedMain = Czk::upToCzk(Czk::percent($mainBase, $share->value));
        $computedSecondary = [] === $taking ? 0 : Czk::upToCzk(Czk::percent($takingBase, $share->value));
        $minimumMain = $this->minimum($calculation, $averageWage->minor(), $mainCounted);
        $minimumSecondary = $this->minimum($calculation, $averageWage->minor(), $taking);
        $maximum = $averageWage->minor() * (int) $calculation->rule('social.maximum_multiple')->value;
        $calculation->socialBase = min(max($computedMain, $minimumMain) + max($computedSecondary, $minimumSecondary), $maximum);
        $calculation->social = Czk::percentUp($calculation->socialBase, $rate->value);
        $input += [
            'computed_base_main' => Czk::text($computedMain),
            'computed_base_secondary' => Czk::text($computedSecondary),
            'minimum_base_main' => Czk::text($minimumMain),
            'minimum_base_secondary' => Czk::text($minimumSecondary),
            'maximum_base' => Czk::text($maximum),
            'base' => Czk::text($calculation->socialBase),
            'rate' => $rate->value,
        ];

        return new Step(
            Step::SOCIAL,
            $input,
            \sprintf(
                'The profit split by the months of each activity, less the months with a benefit all month; a secondary activity takes part when its share reaches the decisive amount less 1/12 for each month without it, or when registered voluntarily. Each part %s %% of its share, at least the minimum base of its months; at most %s average wages; times %s %%, rounded up (%s).',
                $share->value,
                $calculation->rule('social.maximum_multiple')->value,
                $rate->value,
                self::INSTRUCTIONS,
            ),
            $rate->sourceUrl,
            Czk::text($calculation->social),
        );
    }

    /**
     * The months without a claim to a benefit all month.
     *
     * @param list<Month> $months
     *
     * @return list<Month>
     */
    private function withoutBenefit(array $months): array
    {
        $counted = [];
        foreach ($months as $month) {
            if (!$month->benefitAllMonth) {
                $counted[] = $month;
            }
        }

        return $counted;
    }

    /**
     * The months registered for pension insurance voluntarily.
     *
     * @param list<Month> $months
     *
     * @return list<Month>
     */
    private function voluntary(array $months): array
    {
        $voluntary = [];
        foreach ($months as $month) {
            if ($month->voluntaryPension) {
                $voluntary[] = $month;
            }
        }

        return $voluntary;
    }

    /**
     * The minimum base of the months: the monthly minimum of each, rounded up.
     *
     * @param list<Month> $months
     */
    private function minimum(Calculation $calculation, int $averageWage, array $months): int
    {
        $minimum = 0;
        foreach ($months as $month) {
            $minimum += Czk::percentUp($averageWage, $this->minimumShare($calculation, $month));
        }

        return $minimum;
    }

    private function minimumShare(Calculation $calculation, Month $month): string
    {
        if (Month::SECONDARY === $month->activity) {
            return $calculation->rule('social.minimum_share.secondary', $month->first)->value;
        }
        if ($calculation->isStarting()) {
            $calculation->flag(Calculation::UNVERIFIED_STARTING_MINIMUM);

            return $calculation->rule('social.minimum_share.starting', $month->first)->value;
        }

        return $calculation->rule('social.minimum_share.main.settlement', $month->first)->value;
    }
}
