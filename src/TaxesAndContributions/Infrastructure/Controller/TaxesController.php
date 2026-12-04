<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\TaxesAndContributions\Infrastructure\Controller;

use Foresi\Instance\Application\InstanceClock;
use Foresi\Shared\Contract\RefusalKind;
use Foresi\TaxesAndContributions\Application\Estimates;
use Foresi\TaxesAndContributions\Application\ProfileReads;
use Foresi\TaxesAndContributions\Application\TaxesAccess;
use Foresi\TaxesAndContributions\Application\TaxesRefused;
use Foresi\TaxesAndContributions\Contract\EstimateView;
use Foresi\TaxesAndContributions\Contract\ExpenseMethod;
use Foresi\TaxesAndContributions\Infrastructure\Screen\TaxesScreen;
use Foresi\TaxesAndContributions\Infrastructure\Screen\TaxesTables;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The page Money → Taxes and contributions: the year as tabs (last, this and
 * next), what the owner keeps to date beside the year end, the expense
 * methods side by side, the credits, and the steps behind every number in the
 * side sheet (docs/design/overlays.md). Only the owner sees it (B7): a member
 * is refused with 403.
 */
final class TaxesController extends AbstractController
{
    public const string ROUTE = 'app_taxes';

    /** The query value of the steps of the year end rather than of "to date". */
    public const string YEAR_END = 'year_end';

    /** The warning of a change of the expense method, shown on its own with its amount. */
    public const string WARNING_SWITCH_ADJUSTMENT = 'switch_adjustment';

    public function __construct(
        private readonly Estimates $estimates,
        private readonly ProfileReads $profiles,
        private readonly TaxesScreen $screen,
        private readonly TaxesTables $tables,
        private readonly TaxesAccess $access,
        private readonly InstanceClock $clock,
    ) {
    }

    #[Route('/taxes-and-contributions', name: self::ROUTE, methods: ['GET'])]
    public function index(Request $request): Response
    {
        $this->denyUnlessOwner();
        $thisYear = (int) $this->clock->today()->format('Y');
        $year = $request->query->getString('year', (string) $thisYear);
        if (1 !== preg_match('/^[0-9]{1,4}$/', $year)) {
            throw new NotFoundHttpException();
        }
        $built = $this->tables->built($request);
        if (null !== $built) {
            return $this->redirectToRoute(self::ROUTE, $built, Response::HTTP_SEE_OTHER);
        }
        $year = (int) $year;
        $estimate = $this->estimate($year);
        $summary = $this->screen->summary($estimate, $this->profiles->year($year)->chosenMethod);
        $forecast = $this->screen->forecast($estimate);
        $payments = $this->screen->payments($estimate);
        $comparison = $this->screen->comparison($estimate);

        return $this->render('@TaxesAndContributions/taxes/index.html.twig', [
            'year' => $year,
            'tabs' => $this->screen->tabs($year, $thisYear),
            'reason' => $estimate->toDateReason,
            'yearEndReason' => $estimate->yearEndReason,
            'summary' => $summary,
            // Each table is a list with views in a slot of its own (docs/design/list-pages.md, rules 9 and 11), built only when the page shows it.
            'summaryTable' => null === $summary ? null : $this->tables->summary($request, $summary, null !== $forecast),
            'forecast' => $forecast,
            'forecastTable' => null === $summary || null === $forecast ? null : $this->tables->forecast($request, $forecast['rows']),
            'paymentsTable' => [] === $payments ? null : $this->tables->payments($request, $payments),
            'duplicates' => $this->screen->duplicates($estimate),
            'comparison' => $comparison,
            'comparisonTable' => null === $summary || null === $comparison ? null : $this->tables->comparison($request, $comparison),
            'credits' => $this->screen->credits($estimate),
            // The possible duplicates are named in the payments, with their links; the method change has its own warning with the amount.
            'warnings' => $this->screen->notes('warning', array_values(array_diff($estimate->warnings, [EstimateView::WARNING_POSSIBLE_DUPLICATES, self::WARNING_SWITCH_ADJUSTMENT]))),
            'switchAdjustment' => $this->screen->switchAdjustment($estimate),
            'footer' => $this->screen->footer($estimate),
        ]);
    }

    /**
     * The steps behind one number of the page, in the side sheet: each with
     * its input, its rule, where the rule is published and its result. The
     * same URL is a page. With part=year_end, the steps of the year end.
     */
    #[Route('/taxes-and-contributions/steps/{year}/{method}/{step}', name: self::ROUTE.'_steps', requirements: ['year' => '[0-9]{1,4}', 'method' => '[a-z0-9_]{1,20}', 'step' => '[a-z0-9_]{1,20}'], methods: ['GET'])]
    public function steps(Request $request, int $year, string $method, string $step): Response
    {
        $this->denyUnlessOwner();
        $keys = TaxesScreen::CHAINS[$step] ?? throw new NotFoundHttpException();
        $expenseMethod = ExpenseMethod::tryFrom($method) ?? throw new NotFoundHttpException();
        $yearEnd = self::YEAR_END === $request->query->getString('part');
        $estimate = $this->estimate($year);
        $computed = ($yearEnd ? $estimate->yearEnd : $estimate->toDate) ?? throw new NotFoundHttpException();
        try {
            $result = $computed->method($expenseMethod);
        } catch (\OutOfBoundsException $missing) {
            throw new NotFoundHttpException($missing->getMessage(), $missing);
        }

        return $this->render('@TaxesAndContributions/taxes/steps.html.twig', [
            'year' => $year,
            'title' => $this->screen->stepsTitle($step, $expenseMethod, $yearEnd),
            'steps' => $this->screen->steps($result, $keys),
        ]);
    }

    private function estimate(int $year): EstimateView
    {
        try {
            return $this->estimates->of($year);
        } catch (TaxesRefused $refused) {
            if (RefusalKind::Forbidden === $refused->kind()) {
                throw new AccessDeniedHttpException($refused->getMessage(), $refused);
            }
            if ('invalid_year' === $refused->reason()) {
                throw new NotFoundHttpException($refused->getMessage(), $refused);
            }

            throw $refused;
        }
    }

    private function denyUnlessOwner(): void
    {
        if (!$this->access->isOwner()) {
            throw new AccessDeniedHttpException('Only the owner of the organisation sees the taxes and contributions.');
        }
    }
}
