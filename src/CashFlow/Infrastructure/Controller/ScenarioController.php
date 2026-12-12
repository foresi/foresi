<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\CashFlow\Infrastructure\Controller;

use Foresi\CashFlow\Application\CashFlowRefused;
use Foresi\CashFlow\Application\CashFlowStore;
use Foresi\CashFlow\Application\ChangeScenarioInput;
use Foresi\CashFlow\Application\CreateScenarioInput;
use Foresi\CashFlow\Application\DeleteScenarioInput;
use Foresi\CashFlow\Application\Scenarios;
use Foresi\CashFlow\Domain\Scenario;
use Foresi\CashFlow\Infrastructure\ScenarioNames;
use Foresi\Shared\Contract\RefusalKind;
use Foresi\Ui\Contract\Dialog\DialogRequest;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The scenarios of the plan (ADR 0055), a dialog from "⋯ → Scenarios" on the
 * Cash flow page, as the sharing dialog of a project: every scenario in its
 * order with how many planned items it counts, renamed in place, moved up and
 * down, made the main one, copied and deleted, and a new one added empty or
 * with the items of another. Each change is a form of its own that comes back
 * to the dialog with its message; the page under it is loaded again once the
 * dialog closes. The same URL is a page of its own.
 */
final class ScenarioController extends AbstractController
{
    public const string ROUTE = 'app_cash_flow_scenarios';
    public const string TOKEN = 'cash_flow_scenarios';

    public function __construct(
        private readonly Scenarios $scenarios,
        private readonly CashFlowStore $store,
        private readonly ScenarioNames $names,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route('/cash-flow/scenarios', name: self::ROUTE, methods: ['GET'])]
    public function index(Request $request): Response
    {
        return $this->page($request, [], Response::HTTP_OK);
    }

    #[Route('/cash-flow/scenarios', name: 'app_cash_flow_scenario_new', methods: ['POST'])]
    public function create(Request $request): Response
    {
        $this->checkToken($request);
        $values = ['name' => trim($request->request->getString('name')), 'copyFrom' => $request->request->getString('copyFrom')];
        if ('' === $values['name']) {
            return $this->page($request, $values, Response::HTTP_UNPROCESSABLE_ENTITY, 'cash_flow.scenarios.error.name_required');
        }
        try {
            $created = $this->scenarios->create(new CreateScenarioInput($values['name'], '' === $values['copyFrom'] ? null : $values['copyFrom']));
        } catch (CashFlowRefused $refused) {
            $this->denyIfForbidden($refused);

            return $this->page($request, $values, Response::HTTP_UNPROCESSABLE_ENTITY, 'cash_flow.scenarios.error.'.$refused->reason());
        }
        $this->addFlash('success', $this->translator->trans('cash_flow.scenarios.flash.created', ['name' => $this->names->of($created)]));

        return $this->back($request);
    }

    #[Route('/cash-flow/scenarios/{id}/rename', name: 'app_cash_flow_scenario_rename', requirements: ['id' => Requirement::UUID], methods: ['POST'])]
    public function rename(string $id, Request $request): Response
    {
        $this->checkToken($request);
        $scenario = $this->find($id);
        $name = trim($request->request->getString('name'));
        // The main plan the migration made keeps its translated name while nobody gives it one.
        if ($name === ($scenario->name() ?? '')) {
            return $this->back($request);
        }

        return $this->change(new ChangeScenarioInput($id, name: $name), 'cash_flow.scenarios.flash.renamed', $request);
    }

    #[Route('/cash-flow/scenarios/{id}/main', name: 'app_cash_flow_scenario_main', requirements: ['id' => Requirement::UUID], methods: ['POST'])]
    public function main(string $id, Request $request): Response
    {
        $this->checkToken($request);
        $this->find($id);

        return $this->change(new ChangeScenarioInput($id, main: true), 'cash_flow.scenarios.flash.made_main', $request);
    }

    #[Route('/cash-flow/scenarios/{id}/move', name: 'app_cash_flow_scenario_move', requirements: ['id' => Requirement::UUID], methods: ['POST'])]
    public function move(string $id, Request $request): Response
    {
        $this->checkToken($request);
        $all = $this->all();
        $at = array_search($this->find($id), $all, true);
        $to = 'up' === $request->request->getString('direction') ? (int) $at - 1 : (int) $at + 1;
        if ($to < 0 || $to >= \count($all)) {
            return $this->back($request);
        }

        return $this->change(new ChangeScenarioInput($id, position: $to), null, $request);
    }

    #[Route('/cash-flow/scenarios/{id}/delete', name: 'app_cash_flow_scenario_delete', requirements: ['id' => Requirement::UUID], methods: ['POST'])]
    public function delete(string $id, Request $request): Response
    {
        $this->checkToken($request);
        $name = $this->names->of($this->find($id));
        try {
            $this->scenarios->delete(new DeleteScenarioInput($id));
            $this->addFlash('success', $this->translator->trans('cash_flow.scenarios.flash.deleted', ['name' => $name]));
        } catch (CashFlowRefused $refused) {
            $this->denyIfForbidden($refused);
            $this->addFlash('error', $this->translator->trans('cash_flow.scenarios.error.'.$refused->reason()));
        }

        return $this->back($request);
    }

    /**
     * Runs one change and goes back to the dialog with its message; a refusal is told there.
     */
    private function change(ChangeScenarioInput $input, ?string $done, Request $request): Response
    {
        try {
            $scenario = $this->scenarios->change($input);
            $this->addFlash('success', null === $done ? $this->translator->trans('cash_flow.scenarios.flash.moved', ['name' => $this->names->of($scenario)]) : $this->translator->trans($done, ['name' => $this->names->of($scenario)]));
        } catch (CashFlowRefused $refused) {
            $this->denyIfForbidden($refused);
            $this->addFlash('error', $this->translator->trans('cash_flow.scenarios.error.'.$refused->reason()));
        }

        return $this->back($request);
    }

    /**
     * The dialog again with the message of the change, shown inside it while it stays open; a page goes to it.
     */
    private function back(Request $request): Response
    {
        if (DialogRequest::is($request)) {
            return $this->page($request, [], Response::HTTP_OK);
        }

        return $this->redirectToRoute(self::ROUTE, status: Response::HTTP_SEE_OTHER);
    }

    /**
     * @param array{name?: string, copyFrom?: string} $values of the new scenario's form
     */
    private function page(Request $request, array $values, int $status, ?string $error = null): Response
    {
        $all = $this->all();
        $counts = array_fill_keys(array_map(static fn (Scenario $scenario): string => $scenario->id(), $all), 0);
        foreach ($this->store->plannedItems() as $item) {
            foreach ($item->scenarioIds() as $scenarioId) {
                if (isset($counts[$scenarioId])) {
                    ++$counts[$scenarioId];
                }
            }
        }
        $session = $request->hasSession() ? $request->getSession() : null;
        // A change made here shows on the page under the dialog, loaded again when it closes.
        $changed = $session instanceof FlashBagAwareSessionInterface && [] !== $session->getFlashBag()->peek('success');
        $last = \count($all) - 1;
        $rows = [];
        foreach ($all as $at => $scenario) {
            $rows[] = [
                'id' => $scenario->id(),
                'name' => $this->names->of($scenario),
                'value' => $scenario->name() ?? '',
                'main' => $scenario->isMain(),
                'items' => $counts[$scenario->id()],
                'first' => 0 === $at,
                'last' => $last === $at,
            ];
        }
        $sources = ['' => $this->translator->trans('cash_flow.scenarios.field.copy_from_none')];
        foreach ($rows as $row) {
            $sources[$row['id']] = $row['name'];
        }

        return $this->render('@CashFlow/scenarios.html.twig', [
            'rows' => $rows,
            'sources' => $sources,
            'values' => $values + ['name' => '', 'copyFrom' => ''],
            'error' => $error,
            'changed' => $changed,
        ], new Response(status: $status));
    }

    private function find(string $id): Scenario
    {
        foreach ($this->all() as $scenario) {
            if ($scenario->id() === $id) {
                return $scenario;
            }
        }

        throw new NotFoundHttpException('The organisation has no scenario with this id.');
    }

    /**
     * The scenarios in their order, for the people of the organisation only.
     *
     * @return list<Scenario>
     */
    private function all(): array
    {
        try {
            return $this->scenarios->all();
        } catch (CashFlowRefused $refused) {
            $this->denyIfForbidden($refused);
            throw $refused;
        }
    }

    private function denyIfForbidden(CashFlowRefused $refused): void
    {
        if (RefusalKind::Forbidden === $refused->kind()) {
            throw new AccessDeniedHttpException();
        }
    }

    private function checkToken(Request $request): void
    {
        if (!$this->isCsrfTokenValid(self::TOKEN, $request->request->getString('_token'))) {
            throw new AccessDeniedHttpException('Invalid CSRF token.');
        }
    }
}
