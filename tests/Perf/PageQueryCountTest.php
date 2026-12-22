<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Perf;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Foresi\Identity\Application\ManageApiTokens;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/**
 * The SQL queries of each page of the performance baseline (tests/Perf/pages.json), on
 * the tiny data set and on ten times as much. A page whose count grows with the data runs
 * a query per row (N+1); a page over its budget runs more queries than it did when the
 * budget was set. Both fail. When a change adds a query on purpose, raise the budget in the
 * same pull request. Excluded from the default suite; the perf workflow runs it on every
 * pull request (docs/performance.md).
 */
#[Group('perf')]
final class PageQueryCountTest extends WebTestCase
{
    use ClockSensitiveTrait;

    // A header notice queries only from an hour of the day on (RecurringNotices::LATE_HOUR,
    // in the instance's zone), so the pages are counted at one fixed time past it.
    private const string NOW = '2026-12-16 12:00:00 UTC';

    // The factor of the larger data set.
    private const int SCALE = 10;

    /**
     * The queries each page may run, as measured on the tiny set at NOW when the budget was
     * set.
     *
     * @var array<string, int>
     */
    private const array BUDGETS = [
        // A person's membership role is read once a request (DoctrineMembershipDirectory), so
        // the many role checks of a page cost one query between them.
        // The firm is read once a request (FirmReads), though a page asks for it many times.
        'dashboard' => 57,
        // The contact list reads the tags of its page's rows in one query (spec 36.18). The
        // definitions of every list read the scenarios of the cash flow once a request
        // (DoctrineCashFlowStore), for the scenario filter of its lists (ADR 0055).
        'contacts' => 71,
        'contacts search' => 45,
        // The contact's page reads its tags and the firm's tags for the picker (spec 36.18).
        'contact' => 40,
        'invoices' => 92,
        // An invoice's lines are a list with views, which reads its views and the person's
        // remembered display.
        'invoice' => 61,
        'received documents' => 74,
        // The project rows count overdue tasks, so the pages that list projects read the
        // firm's timezone for today once (InstanceClock). The index reads the tags of its rows in
        // one query; a project's page reads its tags and the firm's tags its picker offers.
        'projects' => 49,
        'project' => 121,
        // My priorities is a seventh shipped view of the task list, which a first visit stores
        // one lookup by system key at a time (SavedViews).
        'tasks' => 111,
        // The task page asks Meetings whether the task came from a meeting (MeetingTaskFacts):
        // the module check and one lookup of its action items. Its subtasks are a list with
        // views, which reads its views and the person's remembered display.
        'task' => 90,
        'time week' => 38,
        // The totals of the report are a list with views beside the entries, whose views are read.
        // To an owner it values the unbilled time (ADR 0057): its entries, and the rates of all
        // of it in one read each of projects, people, time settings, clients and deal lines.
        'time report' => 75,
        // The tags of the deals shown are read once for their column (spec 36.18).
        'deals' => 77,
        // The forecast is a list with views, which are read with the columns the person keeps.
        // The unbilled time is a source (ADR 0057), read and valued as in the time report.
        // Its planned items and scenarios are read once a request (DoctrineCashFlowStore).
        // The unbilled time is dated by the days set on projects, the firm's rule (read once a
        // request) and its clients' due days, one read each; its entries are read once a forecast.
        // The remaining budgets are a source (ADR 0067): the budgets of the projects seen, the
        // time logged on them and their time settings, one read each.
        'cash flow' => 80,
        // The tags of the contacts of the answer, in one query (spec 36.18).
        'api contacts' => 11,
        'api invoices' => 9,
        'api time entries' => 8,
    ];

    private KernelBrowser $client;

    protected function setUp(): void
    {
        self::mockTime(self::NOW);
        $this->client = self::createClient();
        $this->client->disableReboot();
    }

    public function testNoPageRunsMoreQueriesWithMoreDataOrMoreThanItsBudget(): void
    {
        $small = $this->countsOf(PerfSize::tiny());
        $scaled = $this->countsOf(PerfSize::scaled(self::SCALE));

        $rows = [];
        $problems = [];
        foreach ($small as $page => $count) {
            $budget = self::BUDGETS[$page] ?? 0;
            $rows[] = ['page' => $page, 'small' => $count, 'scaled' => $scaled[$page], 'budget' => $budget];
            if ($scaled[$page] > $count) {
                $problems[] = \sprintf('%s runs %d queries on the tiny set and %d on %d times as much data.', $page, $count, $scaled[$page], self::SCALE);
            }
            if ($count > $budget) {
                $problems[] = \sprintf('%s runs %d queries, over its budget of %d.', $page, $count, $budget);
            }
        }
        $this->write($rows);

        self::assertSame([], $problems, implode("\n", $problems));
    }

    /**
     * @return array<string, int> the queries of each page, by page name
     */
    private function countsOf(PerfSize $size): array
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->clear();
        $tool = new SchemaTool($em);
        $metadata = $em->getMetadataFactory()->getAllMetadata();
        $tool->dropSchema($metadata);
        $tool->createSchema($metadata);

        $world = PerfData::seed(self::getContainer(), $size);
        $em->clear();
        $token = self::getContainer()->get(ManageApiTokens::class)->issueAsOperator($world->ownerUserId, 'Perf', null)->secret;
        $em->clear();

        $this->client->getCookieJar()->clear();
        $crawler = $this->client->request('GET', '/login');
        $this->client->submit($crawler->filter('form button[type="submit"]')->form(['_username' => $world->ownerEmail, '_password' => PerfData::DEFAULT_PASSWORD]));
        self::assertResponseRedirects();

        $samples = [
            'contact' => $world->contactId,
            'invoice' => $world->invoiceId,
            'project' => $world->projectId,
            'task' => $world->taskId,
            'deal' => $world->dealId,
            'receivedDocument' => $world->receivedDocumentId,
        ];
        $queries = self::getContainer()->get('doctrine.debug_data_holder');
        $counts = [];
        foreach ($this->pages() as $page) {
            $path = preg_replace_callback('/\{(\w+)\}/', static fn (array $key): string => $samples[$key[1]] ?? throw new \LogicException(\sprintf('The seed has no sample %s.', $key[1])), $page['path']);
            \assert(\is_string($path));
            $em->clear();
            $queries->reset();
            $server = $page['api'] ? ['HTTP_AUTHORIZATION' => 'Bearer '.$token] : [];
            $this->client->request('GET', $path, server: $server);
            self::assertResponseIsSuccessful(\sprintf('%s (%s) on the %s set.', $page['name'], $path, $size->name));
            $counts[$page['name']] = \count($queries->getData()['default'] ?? []);
        }

        return $counts;
    }

    /**
     * @return list<array{name: string, path: string, api: bool}>
     */
    private function pages(): array
    {
        $json = json_decode((string) file_get_contents(__DIR__.'/pages.json'), true, flags: \JSON_THROW_ON_ERROR);
        \assert(\is_array($json) && \is_array($json['pages']));

        return array_map(static function (mixed $page): array {
            \assert(\is_array($page) && \is_string($page['name']) && \is_string($page['path']));

            return ['name' => $page['name'], 'path' => $page['path'], 'api' => true === ($page['api'] ?? false)];
        }, array_values($json['pages']));
    }

    /**
     * @param list<array{page: string, small: int, scaled: int, budget: int}> $rows
     */
    private function write(array $rows): void
    {
        $root = self::getContainer()->getParameter('kernel.project_dir');
        $dir = $root.'/var/perf';
        if (!is_dir($dir)) {
            mkdir($dir, 0o777, true);
        }
        file_put_contents($dir.'/queries.json', json_encode(['scale' => self::SCALE, 'pages' => $rows], \JSON_PRETTY_PRINT | \JSON_THROW_ON_ERROR)."\n");
    }
}
