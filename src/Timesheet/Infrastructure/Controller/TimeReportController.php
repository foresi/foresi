<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Timesheet\Infrastructure\Controller;

use Foresi\Identity\Application\OwnerCheck;
use Foresi\Identity\Application\People;
use Foresi\Identity\Domain\Role;
use Foresi\Instance\Application\InstanceClock;
use Foresi\Party\Application\PartyQuery;
use Foresi\Shared\Application\ActorRole;
use Foresi\Shared\Application\View\Condition;
use Foresi\Shared\Application\View\DateRange;
use Foresi\Shared\Application\View\FilterRows;
use Foresi\Shared\Application\View\InvalidFilter;
use Foresi\Shared\Application\View\ListDefinition;
use Foresi\Shared\Application\View\ListSlot;
use Foresi\Shared\Application\View\ListTables;
use Foresi\Shared\Application\View\ListView;
use Foresi\Shared\Application\View\ListViews;
use Foresi\Shared\Application\View\ViewFilter;
use Foresi\Shared\Application\View\WorkingFilter;
use Foresi\Shared\Domain\Money;
use Foresi\Shared\Infrastructure\View\FilterSheet;
use Foresi\Timesheet\Application\BillableHours;
use Foresi\Timesheet\Application\TimeEntryRow;
use Foresi\Timesheet\Application\TimeGrouping;
use Foresi\Timesheet\Application\TimeQueries;
use Foresi\Timesheet\Application\TimeReportFilter;
use Foresi\Timesheet\Application\TimeTotal;
use Foresi\Timesheet\Application\UnbilledTime;
use Foresi\Timesheet\Application\UnbilledValue;
use Foresi\Timesheet\Application\ValuedTime;
use Foresi\Timesheet\Application\View\TimeReportLists;
use Foresi\Timesheet\Application\View\TimeTotalLists;
use Foresi\Timesheet\Infrastructure\Column\TimeReportColumns;
use Foresi\Timesheet\Infrastructure\Column\TimeReportEntryRow;
use Foresi\Timesheet\Infrastructure\Column\TimeTotalColumns;
use Foresi\Timesheet\Infrastructure\Export\TimeReportCsv;
use Foresi\Ui\Column\RememberedDisplay;
use Foresi\Ui\Contract\Opens;
use Foresi\Ui\Contract\WorkingDisplay;
use Foresi\Ui\Contract\WorkingState;
use Foresi\Ui\Format\DurationText;
use Foresi\Ui\Format\MoneyText;
use Foresi\Ui\View\ViewBar;
use Foresi\Work\Application\WorkQueries;
use Foresi\Work\Contract\ProjectClients;
use Foresi\Work\Infrastructure\Controller\ProjectController;
use Foresi\Work\Infrastructure\Controller\TaskController;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\InputBag;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The time report "Výkaz" on saved views, as every list has them: All, This month (the
 * view it opens on, as the report showed this month unless asked otherwise) and Last
 * month, the person's own views, the filter sheet (the day, the project, the client, the
 * person, billable, invoiced) and the Settings sheet of its entries. What the totals add
 * up by (project, person or task) is the view's display, kept with it as its columns
 * are (D-display-2); the totals are a list of their own beside the entries, under their
 * own slot (docs/design/list-pages.md, rule 8). Its sums, its totals and its entries, newest first (Freelo reports,
 * Productive "invoiced = no"); the header downloads the entries as CSV with the same
 * filter. It holds only the time the person sees: with its task, or with the whole
 * project for time without one. Guests have no time: the page is closed to them.
 *
 * The addresses of the report before saved views (?period=, ?from=, ?until=, ?project=,
 * ?client=, ?person=, ?billable=, ?invoiced=) open the same time as a working filter.
 */
final class TimeReportController extends AbstractController
{
    public const string ROUTE = 'app_time_report';
    public const string TOKEN = 'work_time_report';
    public const string UNBILLED_ROUTE = 'app_time_unbilled';
    /** What the totals add up by, the default first. */
    private const array GROUPS = ['project', 'person', 'task'];
    /** The fields of the report's address before saved views. */
    private const array LEGACY = ['period', 'from', 'until', 'project', 'client', 'person', 'billable', 'invoiced'];
    /** The list slot of the totals, whose view, filter and columns are apart from the entries'. */
    private const string TOTALS = 'totals';
    private const int MAX_QUERY = 100;
    private const int MAX_SEARCH = 100;

    public function __construct(
        private readonly TimeQueries $time,
        private readonly WorkQueries $work,
        private readonly People $people,
        private readonly InstanceClock $clock,
        private readonly TranslatorInterface $translator,
        private readonly DurationText $format,
        private readonly TimeReportCsv $csv,
        private readonly OwnerCheck $owner,
        private readonly PartyQuery $parties,
        private readonly ListViews $listViews,
        private readonly ActorRole $actorRole,
        private readonly RememberedDisplay $rememberedDisplay,
        private readonly ViewBar $viewBar,
        private readonly FilterSheet $filterSheet,
        private readonly TimeTotalLists $totalLists,
        private readonly TimeTotalColumns $totalColumns,
        /** @var ListTables<WorkingState> */
        private readonly ListTables $listTable,
        private readonly UnbilledTime $unbilled,
        private readonly MoneyText $money,
        private readonly ?ProjectClients $clients = null,
    ) {
    }

    #[Route('/time/report', name: self::ROUTE, methods: ['GET'])]
    public function index(Request $request): Response
    {
        // The entries are the page's first list; the totals keep their state under their own slot.
        $page = $request->query->all();
        $slot = ListSlot::first($page, self::TOTALS);
        $totalSlot = ListSlot::named(self::TOTALS, $page);
        $input = $slot->input();
        // The builder's rows (spec D11) become the working filter of their table, in the address.
        $built = $input->has(FilterRows::MARKER) ? $slot->with($this->builtQuery($input)) : $this->listTable->built($totalSlot, $this->totalLists->list());
        if (null !== $built) {
            return $this->redirectToRoute(self::ROUTE, $built, Response::HTTP_SEE_OTHER);
        }
        $legacy = $this->legacyQuery($input);
        if (null !== $legacy) {
            return $this->redirectToRoute(self::ROUTE, $slot->with($legacy), Response::HTTP_SEE_OTHER);
        }
        [$views, $view, $shown] = $this->reportViews($input);
        $list = TimeReportLists::list();
        $filterParam = WorkingFilter::param($shown, $view->filter);
        $text = trim(mb_substr($input->getString('q'), 0, self::MAX_SEARCH));
        // The columns and the grouping, kept in the address next to the view and for the person (spec D10, D-display-3).
        // Only an owner sees rates, so only an owner sees what the time left to invoice is worth (ADR 0057).
        $owner = $this->owner->isOwner();
        $working = $this->rememberedDisplay->read(TimeReportColumns::LIST, [TimeReportColumns::MONEY => $owner], $list->key, $view, $input->all(), self::GROUPS, filters: $list);
        $grouping = TimeGrouping::tryFrom($working->display->groupBy ?? '') ?? TimeGrouping::Project;
        $query = array_filter(['view' => $view->key, 'q' => '' === $text ? null : $text, WorkingFilter::PARAM => $filterParam], static fn (?string $value): bool => null !== $value) + $working->query;
        $bar = $this->viewBar->of($list, $views, $view, $shown, '', '', $working, self::ROUTE, '' === $text ? [] : ['q' => $text], $slot);
        $report = $this->time->report(TimeReportFilter::ofView($shown, $text), $grouping, max(1, $input->getInt('page', 1)));
        $unbilled = $owner ? $this->unbilled->entries(TimeReportFilter::ofView($shown, $text)) : null;
        $toInvoice = null === $unbilled ? null : $this->toInvoiceByTotal($grouping, $unbilled);
        $options = $this->options();
        $url = fn (array $own): string => $this->generateUrl(self::ROUTE, $slot->with($own));
        $totals = 0 === $report->entryCount ? null : $this->totals($totalSlot, $grouping, $report->totals, $toInvoice);
        // A strip holds four figures: an owner sees what is left to invoice in place of the time not billable,
        // which the total and the billable time tell. It is the sum of the projects' values, each valued as an
        // invoice line by project bills it.
        $kpis = [
            ['label' => $this->translator->trans('timesheet.time.report.total'), 'value' => $this->format->shown($report->totalMinutes)],
            ['label' => $this->translator->trans('timesheet.time.report.billable_total'), 'value' => $this->format->shown($report->billableMinutes)],
            null === $unbilled
                ? ['label' => $this->translator->trans('timesheet.time.report.unbillable_total'), 'value' => $this->format->shown($report->totalMinutes - $report->billableMinutes)]
                : $this->toInvoiceKpi($this->sum($this->toInvoiceByTotal(TimeGrouping::Project, $unbilled))),
            ['label' => $this->translator->trans('timesheet.time.report.entries'), 'value' => (string) $report->entryCount],
        ];
        $entriesToInvoice = $this->toInvoiceOfEntries($unbilled);

        return $this->render('@Timesheet/time/report.html.twig', [
            'query' => $query,
            'slotKept' => $slot->kept(),
            'text' => $text,
            'view' => $view->key,
            'working' => $filterParam ?? '',
            ...$this->filterSheet->of($list, $shown, fn (ViewFilter $next): string => $url([WorkingFilter::PARAM => WorkingFilter::param($next, $view->filter)] + array_diff_key($query, [WorkingFilter::PARAM => true])), $this->references($options), pinned: $working->pinned, slot: $slot),
            ...$bar,
            ...$this->viewTabs($views, $view->key, $query, $bar['viewBar']['modified'], $url),
            'range' => $this->range($shown, $view),
            'kpis' => $kpis,
            'empty' => 0 === $report->entryCount,
            'totals' => $totals,
            'totalSums' => null === $totals ? [] : $this->totalSums($report->totals, $totals['rows'], $toInvoice),
            'grouping' => $grouping->value,
            'groupings' => array_map(fn (TimeGrouping $group): array => [
                'label' => $this->translator->trans('timesheet.time.report.by.'.$group->value),
                'href' => $url([WorkingDisplay::GROUP => $group->value] + array_diff_key($query, [WorkingDisplay::GROUP => true])),
                'checked' => $group === $grouping,
            ], TimeGrouping::cases()),
            'entryColumns' => $working->display->table(),
            'entryRows' => array_map(fn (TimeEntryRow $entry): array => $this->entryRow($entry, $working, $entriesToInvoice), $report->entries),
            'picker' => $this->picker($working, $query, $slot),
            'workingQuery' => $working->query,
            'entryCount' => $report->entryCount,
            'page' => $report->page,
            'pages' => $report->pages,
            'baseUrl' => $url($query),
            // Only an owner sees rates, so only an owner sees the actions that bill time; the client of the filter comes along.
            'billing' => $this->owner->isOwner() ? ['clientId' => $this->client($shown)] : null,
        ]);
    }

    /**
     * The time of a project waiting to be invoiced, where a cash-flow item of unbilled
     * time leads (ADR 0057): the report of all time, billable, not invoiced, of the project.
     */
    #[Route('/time/unbilled/{id}', name: self::UNBILLED_ROUTE, requirements: ['id' => Requirement::UUID], methods: ['GET'])]
    public function unbilled(string $id): \Symfony\Component\HttpFoundation\RedirectResponse
    {
        $filter = new ViewFilter([
            new Condition(TimeReportLists::PROJECT, 'is', $id),
            new Condition(TimeReportLists::BILLABLE, 'is', true),
            new Condition(TimeReportLists::INVOICED, 'is', false),
        ]);

        return $this->redirectToRoute(self::ROUTE, array_filter(['view' => ListDefinition::ALL, WorkingFilter::PARAM => WorkingFilter::param($filter, new ViewFilter())], static fn (?string $value): bool => null !== $value));
    }

    /**
     * Downloads every entry of the report as its view and filter stand, oldest first.
     */
    #[Route('/time/report/export', name: 'app_time_report_export', methods: ['POST'])]
    public function export(Request $request): StreamedResponse
    {
        if (!$this->isCsrfTokenValid(self::TOKEN, $request->request->getString('_token'))) {
            throw new AccessDeniedHttpException('Invalid CSRF token.');
        }
        [, , $shown] = $this->reportViews($request->request);
        $text = trim(mb_substr($request->request->getString('q'), 0, self::MAX_SEARCH));
        $period = $this->period($shown);
        $name = $this->translator->trans('timesheet.time.report.file').(null === $period ? '' : \sprintf('_%s_%s', $period[0]->format('Y-m-d'), $period[1]->format('Y-m-d'))).'.csv';
        // The request has ended by the time the response streams, and its locale with it.
        $locale = $request->getLocale();
        $response = new StreamedResponse(function () use ($shown, $text, $locale): void {
            $this->csv->write($this->time->reportEntries(TimeReportFilter::ofView($shown, $text)), 'php://output', $locale);
        });
        $response->headers->set('Content-Type', 'text/csv; charset=utf-8');
        $response->headers->set('Content-Disposition', HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $name, 'time.csv'));
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }

    /**
     * The projects a project condition picks from: those the person sees, archived ones
     * after the active ones, with their client.
     */
    #[Route('/time/report/projects', name: 'app_time_report_projects', methods: ['GET'])]
    public function projects(Request $request): JsonResponse
    {
        return $this->picked($this->options()['projects'], $request);
    }

    /**
     * The people a person condition picks from: the staff of the organisation, by name.
     */
    #[Route('/time/report/people', name: 'app_time_report_people', methods: ['GET'])]
    public function people(Request $request): JsonResponse
    {
        return $this->picked($this->options()['people'], $request);
    }

    /**
     * @param array<string, string> $offered
     */
    private function picked(array $offered, Request $request): JsonResponse
    {
        $q = mb_strtolower(trim(mb_substr($request->query->getString('q'), 0, self::MAX_QUERY)));
        $results = [];
        foreach ($offered as $id => $label) {
            if ('' === $q || str_contains(mb_strtolower($label), $q)) {
                $results[] = ['id' => $id, 'label' => $label];
            }
        }

        return $this->json(['results' => $results]);
    }

    /**
     * The report's views as its address names them (spec D10): the person's views, the
     * one ?view= names, This month when it names none, and the filter the report shows,
     * the view's own unless f= changed it. Reset of All names no view but the view's own
     * display (empty widths=), and opens All again.
     *
     * @param InputBag<string>|InputBag<bool|float|int|string|null> $input
     *
     * @return array{list<ListView>, ListView, ViewFilter}
     */
    private function reportViews(InputBag $input): array
    {
        $list = TimeReportLists::list();
        $views = $this->listViews->of($list, $this->actorRole->userId());
        $key = $input->getString('view', '' === $input->getString(WorkingDisplay::WIDTHS, '-') ? ListDefinition::ALL : TimeReportLists::THIS_MONTH);
        $view = ListViews::chosen($views, $key);

        return [$views, $view, WorkingFilter::decode($input->getString(WorkingFilter::PARAM), $list) ?? $view->filter];
    }

    /**
     * The report's address after the builder's Apply: what the sheet sent, its rows read
     * into the working filter, which is left out when it is the view's own.
     *
     * @param InputBag<string>|InputBag<bool|float|int|string|null> $input
     *
     * @return array<string, mixed>
     */
    private function builtQuery(InputBag $input): array
    {
        [, $view] = $this->reportViews($input);
        $query = array_diff_key($input->all(), [FilterRows::PARAM => true, FilterRows::MARKER => true, WorkingFilter::PARAM => true, 'view' => true, 'page' => true]);

        return array_filter($query + ['view' => $view->key, WorkingFilter::PARAM => WorkingFilter::param(FilterRows::parse($input->all(FilterRows::PARAM), TimeReportLists::list()), $view->filter)], static fn (mixed $value): bool => null !== $value && '' !== $value);
    }

    /**
     * The address of the report before saved views as a view and its working filter
     * (spec D12): the period it named, This month unless another, with the dates of a
     * custom one as a range, and each filter it had as a condition. Null for an address
     * that names none of them.
     *
     * @param InputBag<string>|InputBag<bool|float|int|string|null> $input
     *
     * @return array<string, string>|null
     */
    private function legacyQuery(InputBag $input): ?array
    {
        if ($input->has('view') || [] === array_intersect(array_keys($input->all()), self::LEGACY)) {
            return null;
        }
        $period = TimeReportLists::LAST_MONTH === $input->getString('period') ? TimeReportLists::LAST_MONTH : TimeReportLists::THIS_MONTH;
        $base = TimeReportLists::period($period);
        $from = $this->day($input->getString('from'));
        $until = $this->day($input->getString('until'));
        $conditions = [null !== $from && null !== $until && 'custom' === $input->getString('period')
            ? new Condition(TimeReportLists::WORKED_ON, 'between', ['from' => min($from, $until), 'to' => max($from, $until)])
            : $base];
        foreach ([TimeReportLists::PROJECT, TimeReportLists::CLIENT, TimeReportLists::PERSON] as $field) {
            if ('' !== $input->getString($field)) {
                $conditions[] = new Condition($field, 'is', $input->getString($field));
            }
        }
        foreach ([TimeReportLists::BILLABLE, TimeReportLists::INVOICED] as $field) {
            $choice = ['yes' => true, 'no' => false][$input->getString($field)] ?? null;
            if (null !== $choice) {
                $conditions[] = new Condition($field, 'is', $choice);
            }
        }
        $kept = array_diff_key($input->all(), array_flip([...self::LEGACY, 'shown', 'page']));

        return array_filter(['view' => $period, WorkingFilter::PARAM => WorkingFilter::param(new ViewFilter($conditions), ViewFilter::all($base))], static fn (?string $value): bool => null !== $value) + array_filter($kept, \is_string(...));
    }

    private function day(string $value): ?string
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return false !== $date && $date->format('Y-m-d') === $value ? $value : null;
    }

    /**
     * The first and the last day of the period the filter's one day condition names, as
     * "is" or "between"; null for any other filter.
     *
     * @return array{\DateTimeImmutable, \DateTimeImmutable}|null
     */
    private function period(ViewFilter $filter): ?array
    {
        $days = $filter->on(TimeReportLists::WORKED_ON);
        $condition = 1 === \count($days) ? $days[0] : null;
        if (!$condition instanceof Condition || !\in_array($condition->op, ['is', 'between'], true)) {
            return null;
        }
        $today = $this->clock->today();
        try {
            [$start, $end] = 'between' === $condition->op && \is_array($condition->value)
                ? [DateRange::of($condition->value['from'] ?? null, $today)->start, DateRange::of($condition->value['to'] ?? null, $today)->end]
                : [DateRange::of($condition->value, $today)->start, DateRange::of($condition->value, $today)->end];
        } catch (InvalidFilter) {
            return null;
        }

        return [$start, $end->modify('-1 day')];
    }

    /**
     * The heading of the report: the days of its period, all the time when it names no
     * day, or the view's name for any other condition on the day.
     */
    private function range(ViewFilter $filter, ListView $view): string
    {
        $period = $this->period($filter);
        if (null !== $period) {
            $date = $this->translator->trans('format.date');

            return $this->translator->trans('timesheet.time.week_range', ['from' => $period[0]->format($date), 'until' => $period[1]->format($date)]);
        }
        if ([] === $filter->on(TimeReportLists::WORKED_ON)) {
            return $this->translator->trans('timesheet.time.report.range_all');
        }

        return $view->translated ? $this->translator->trans($view->name) : $view->name;
    }

    /**
     * The client the filter names alone, which the actions that bill time start from.
     */
    private function client(ViewFilter $filter): ?string
    {
        $clients = $filter->on(TimeReportLists::CLIENT);
        $condition = 1 === \count($clients) ? $clients[0] : null;

        return $condition instanceof Condition && 'is' === $condition->op && \is_string($condition->value) ? $condition->value : null;
    }

    /**
     * What each reference of the builder picks from and how it names an id: the
     * projects and the people the report offers, and any contact as a client.
     *
     * @param array{projects: array<string, string>, people: array<string, string>} $options
     *
     * @return array<string, array{url: string, name: \Closure(string): ?string}>
     */
    private function references(array $options): array
    {
        $references = [
            TimeReportLists::PROJECTS => ['url' => $this->generateUrl('app_time_report_projects'), 'name' => static fn (string $id): ?string => $options['projects'][$id] ?? null],
            TimeReportLists::PEOPLE => ['url' => $this->generateUrl('app_time_report_people'), 'name' => static fn (string $id): ?string => $options['people'][$id] ?? null],
        ];
        // A client is picked from the address book; without it a project has no client to pick.
        if ($this->clients instanceof ProjectClients) {
            $references[TimeReportLists::CONTACTS] = ['url' => $this->clients->pickerUrl(), 'name' => fn (string $id): ?string => $this->parties->find($id)?->displayName()];
        }

        return $references;
    }

    /**
     * The tabs of the report and the other views of its Settings sheet (spec D7): All and the primary
     * views as tabs, the other views in the menu. The report counts none (D9). Every link
     * names its view, as the report's address without one opens This month.
     *
     * @param list<ListView>                          $views
     * @param array<string, string>                   $query
     * @param \Closure(array<string, string>): string $url   the report with a state of its own
     *
     * @return array{tabs: list<array<string, mixed>>, moreViews: list<array<string, mixed>>}
     */
    private function viewTabs(array $views, string $active, array $query, bool $modified, \Closure $url): array
    {
        [$primary, $overflow] = ListViews::placed($views);
        $link = fn (ListView $view): array => [
            'label' => $view->translated ? $this->translator->trans($view->name) : $view->name,
            // A view opens with its own filter and display: the changed ones belong to the view they were changed on (spec D10).
            'href' => $url(['view' => $view->key] + array_diff_key($query, ['view' => true, WorkingFilter::PARAM => true] + array_flip(WorkingDisplay::KEYS))),
            'active' => $view->key === $active,
            'modified' => $modified && $view->key === $active,
            'private' => $view->private,
        ];

        return ['tabs' => array_map($link, $primary), 'moreViews' => array_map($link, $overflow)];
    }

    /**
     * The Settings sheet: what it keeps of the report, and the report without the changed columns.
     *
     * @param array<string, string> $query
     *
     * @return array<string, mixed>
     */
    private function picker(WorkingState $working, array $query, ListSlot $slot): array
    {
        $kept = array_diff_key($query, array_flip([WorkingDisplay::COLUMNS]));

        return [
            'keep' => $kept,
            'columns' => $working->picker(),
            // Empty widths name the view's own display, which forgets the one remembered (D-display-3).
            'resetHref' => $this->generateUrl(self::ROUTE, $slot->with($kept + [WorkingDisplay::WIDTHS => ''])),
            'modified' => $working->modified,
            'slot' => $slot,
        ];
    }

    /**
     * The projects the person sees, archived ones after the active ones, and the people
     * of the organisation, by name.
     *
     * @return array{projects: array<string, string>, people: array<string, string>}
     */
    private function options(): array
    {
        $projects = $people = [];
        foreach ([false, true] as $archived) {
            foreach ($this->work->projects($archived) as $project) {
                $projects[$project->id] = $archived ? $this->translator->trans('timesheet.time.report.archived', ['name' => $project->name]) : $project->name;
            }
        }
        foreach ($this->people->all() as $person) {
            if (Role::Guest !== $person->role) {
                $people[$person->membershipId] = $person->name;
            }
        }
        asort($people, \SORT_NATURAL | \SORT_FLAG_CASE);

        return ['projects' => $projects, 'people' => $people];
    }

    /**
     * The totals as a list with views, whatever they add up by (TimeTotalLists).
     *
     * @param list<TimeTotal>                   $records
     * @param array<string, UnbilledValue>|null $toInvoice what is left to invoice by total, for an owner
     *
     * @return array{rows: list<array<string, mixed>>, ...}
     */
    private function totals(ListSlot $slot, TimeGrouping $grouping, array $records, ?array $toInvoice): array
    {
        $list = $this->totalLists->list();
        $valueOf = fn (TimeTotal $total, string $field): string|int => TimeTotalLists::NAME === $field ? $this->totalColumns->name($total) : $total->entries;
        $page = $this->listTable->of($slot, $list, TimeTotalColumns::LIST, self::ROUTE, 'report-totals', $records, $this->totalRow(...), $valueOf, fn (TimeTotal $total): string => $this->totalColumns->name($total).' '.$total->detail, $this->translator->trans('timesheet.time.report.search_totals'), context: fn (): array => [TimeTotalColumns::GROUP => $grouping->value] + (null === $toInvoice ? [] : [TimeTotalColumns::TO_INVOICE => array_filter(array_map($this->toInvoiceText(...), $toInvoice), \is_string(...))]));
        /** @var list<array<string, mixed>> $rows */
        $rows = $page->table['rows'];

        return ['rows' => $rows] + $page->with($this->filterSheet->of($list, $page->shown, $page->href, pinned: $page->pinned, slot: $slot));
    }

    /**
     * @return array<string, mixed>
     */
    private function totalRow(TimeTotal $total, WorkingState $working): array
    {
        return [
            'id' => $total->key,
            'label' => $this->totalColumns->name($total),
            'secondary' => $total->detail,
            'cells' => $working->display->cells($total),
        ];
    }

    /**
     * What the totals shown add up to, under their columns.
     *
     * @param list<TimeTotal>                   $records
     * @param list<array<string, mixed>>        $rows      those the list shows
     * @param array<string, UnbilledValue>|null $toInvoice what is left to invoice by total, for an owner
     *
     * @return array<string, string>
     */
    private function totalSums(array $records, array $rows, ?array $toInvoice): array
    {
        $shown = array_column($rows, 'id', 'id');
        $sums = ['minutes' => 0, 'billable' => 0, 'entries' => 0];
        foreach ($records as $total) {
            if (isset($shown[$total->key])) {
                $sums['minutes'] += $total->minutes;
                $sums['billable'] += $total->billableMinutes;
                $sums['entries'] += $total->entries;
            }
        }

        $texts = ['minutes' => $this->format->shown($sums['minutes']), 'billable' => $this->format->shown($sums['billable']), 'entries' => (string) $sums['entries']];
        if (null !== $toInvoice) {
            // The sum of the rows' amounts, each as its row shows it.
            $texts['to_invoice'] = $this->toInvoiceText($this->sum(array_intersect_key($toInvoice, $shown))) ?? '';
        }

        return $texts;
    }

    /**
     * The value of the time left to invoice of each total, by its key: a project, a
     * person, or a task (a project's time without a task under the project's key and "/").
     *
     * @param list<ValuedTime> $unbilled
     *
     * @return array<string, UnbilledValue>
     */
    private function toInvoiceByTotal(TimeGrouping $grouping, array $unbilled): array
    {
        $groups = [];
        foreach ($unbilled as $time) {
            $key = match ($grouping) {
                TimeGrouping::Project => $time->entry->projectId,
                TimeGrouping::Person => $time->entry->membershipId,
                TimeGrouping::Task => $time->entry->projectId.'/'.($time->entry->taskId ?? ''),
            };
            $groups[$key][] = $time;
        }

        return array_map(UnbilledValue::of(...), $groups);
    }

    /**
     * What is left to invoice of each entry of the page, in words, by its id: its value,
     * or "No rate".
     *
     * @param list<ValuedTime>|null $unbilled
     *
     * @return array<string, string>
     */
    private function toInvoiceOfEntries(?array $unbilled): array
    {
        $texts = [];
        foreach ($unbilled ?? [] as $time) {
            $texts[$time->entry->id] = $time->rate instanceof Money
                ? $this->money->shown($time->rate->multipliedBy(BillableHours::decimal($time->minutes())))
                : $this->translator->trans('timesheet.time.report.no_rate');
        }

        return $texts;
    }

    /**
     * The KPI of the time left to invoice: its amounts, with its time and the time without a rate under them.
     *
     * @return array<string, mixed>
     */
    private function toInvoiceKpi(UnbilledValue $value): array
    {
        $notes = [];
        if (!$value->isEmpty()) {
            $notes[] = $this->translator->trans('timesheet.time.report.to_invoice_time', ['time' => $this->format->shown($value->minutes)]);
        }
        if ($value->unratedMinutes > 0) {
            $notes[] = $this->translator->trans('timesheet.time.report.unrated', ['time' => $this->format->shown($value->unratedMinutes)]);
        }

        return [
            'label' => $this->translator->trans('timesheet.time.report.to_invoice'),
            'value' => $this->toInvoiceText($value) ?? $this->translator->trans('timesheet.time.report.nothing_to_invoice'),
            'note' => [] === $notes ? null : implode(' · ', $notes),
        ];
    }

    /**
     * A value left to invoice in words: its amounts, or "No rate" for time that has none; null for no time.
     */
    private function toInvoiceText(UnbilledValue $value): ?string
    {
        return $this->amounts($value) ?? ($value->unratedMinutes > 0 ? $this->translator->trans('timesheet.time.report.no_rate') : null);
    }

    /**
     * The amounts, one per currency, joined with a plus; never converted.
     */
    private function amounts(UnbilledValue $value): ?string
    {
        $texts = array_map($this->money->shown(...), array_values($value->amounts));

        return [] === $texts ? null : implode(' + ', $texts);
    }

    /**
     * Values added up, their amounts per currency.
     *
     * @param array<string, UnbilledValue> $values
     */
    private function sum(array $values): UnbilledValue
    {
        $amounts = [];
        foreach ($values as $value) {
            foreach ($value->amounts as $code => $amount) {
                $amounts[$code] = isset($amounts[$code]) ? $amounts[$code]->plus($amount) : $amount;
            }
        }
        ksort($amounts);

        return new UnbilledValue(
            array_sum(array_map(static fn (UnbilledValue $value): int => $value->minutes, $values)),
            array_sum(array_map(static fn (UnbilledValue $value): int => $value->unratedMinutes, $values)),
            $amounts,
        );
    }

    /**
     * @param array<string, string> $toInvoice what is left to invoice of the entries, by id
     *
     * @return array<string, mixed>
     */
    private function entryRow(TimeEntryRow $entry, WorkingState $working, array $toInvoice): array
    {
        $title = $entry->taskTitle ?? $entry->projectName;
        $day = $entry->workedOn->format($this->translator->trans('format.date'));

        return [
            'id' => $entry->id,
            'href' => null === $entry->taskId ? $this->generateUrl(ProjectController::PROJECT_ROUTE, ['id' => $entry->projectId]) : $this->generateUrl(TaskController::ROUTE, ['id' => $entry->taskId]),
            // A task opens in the sheet; a project is a place of its own, its page.
            'opens' => null === $entry->taskId ? Opens::PAGE : Opens::SHEET,
            'label' => $title,
            // On a phone the line under the work says when, who and where.
            'secondary' => implode(' · ', null === $entry->taskId ? [$day, $entry->personName] : [$day, $entry->personName, $entry->projectName]),
            'cells' => $working->display->cells(new TimeReportEntryRow(
                $title,
                $entry->projectName,
                $entry->personName,
                $day,
                $entry->note,
                $entry->billable ? ['text' => $this->translator->trans('timesheet.time.billable'), 'tone' => 'green'] : null,
                $this->format->shown((int) $entry->minutes),
                $toInvoice[$entry->id] ?? null,
            )),
        ];
    }
}
