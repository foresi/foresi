<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Timesheet\Integration\Ui\Controller;

use Doctrine\ORM\EntityManagerInterface;
use Foresi\Identity\Domain\Membership;
use Foresi\Identity\Domain\Role;
use Foresi\Tests\Identity\Support\SignedInBrowser;
use Foresi\Tests\Ui\Support\ListPageAssertions;
use Foresi\Timesheet\Application\View\ProjectBudgetLists;
use Foresi\Timesheet\Domain\TimeEntry;
use Foresi\Work\Domain\Project;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The third view of time, the budgets of the projects (ADR 0067): a list with views of every
 * project with a budget, its hours, and for an owner the rate and what the hours left are worth.
 */
final class TimeBudgetsControllerTest extends WebTestCase
{
    use ListPageAssertions;

    private KernelBrowser $client;
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->em = self::getContainer()->get('doctrine.orm.entity_manager');
    }

    public function testTheBudgetsAreAListWithViews(): void
    {
        $this->signIn(Role::Owner);
        self::assertListWithViews(self::getContainer()->get(ProjectBudgetLists::class), 'timesheet.project_budgets', ['project', 'client', 'left', 'over', 'archived'], ['all' => false, 'over_budget' => true, 'archived' => false]);
    }

    public function testAnOwnerSeesWhatTheHoursLeftAreWorth(): void
    {
        $this->signIn(Role::Owner);
        $crawler = $this->client->request('GET', '/time/budgets');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-time-budgets]', 'No project has a budget');
        self::assertContains('Budgets', $crawler->filter('[data-time-budgets] nav a, [data-time-budgets] [role="tablist"] a')->each(static fn ($tab): string => trim($tab->text())));

        $pilot = $this->project('Pilot', '50');
        $over = $this->project('Over', '1');
        $this->rate($pilot, 95_000);
        $this->logged($over, 90);

        $crawler = $this->client->request('GET', '/time/budgets');
        self::assertResponseIsSuccessful();
        self::assertListTable($crawler, '[data-time-budgets]', ['widths' => '']);
        $rows = $crawler->filter('[data-time-budgets] tbody tr')->each(static fn ($row): string => trim((string) preg_replace('/\s+/u', ' ', $row->text())));
        self::assertCount(2, $rows);
        self::assertStringContainsString('Over', $rows[0]);
        self::assertStringContainsString('-0.5 h', $rows[0]);
        self::assertStringContainsString('Over budget', $rows[0]);
        self::assertStringContainsString('No rate', $rows[0]);
        self::assertStringContainsString('Pilot', $rows[1]);
        self::assertStringContainsString('50 h', $rows[1]);
        self::assertMatchesRegularExpression('/47,500\.00/u', $rows[1]);
        self::assertSelectorTextContains('[data-time-budgets] thead', 'Left to invoice');
        // A row opens the project's Budget tab.
        self::assertSame('/projects/'.$pilot.'?tab=budget', $crawler->filter('[data-time-budgets] tbody tr')->eq(1)->filter('a')->first()->attr('href'));

        // Over budget is a view of its own.
        $crawler = $this->client->request('GET', '/time/budgets?view=over_budget');
        self::assertCount(1, $crawler->filter('[data-time-budgets] tbody tr'));

        // The cash flow's item leads to the project's Budget tab.
        $this->client->request('GET', '/time/budgets/'.$pilot);
        self::assertResponseRedirects('/projects/'.$pilot.'?tab=budget');
    }

    public function testAMemberSeesTheHoursWithoutMoney(): void
    {
        $this->signIn(Role::Member);
        $pilot = $this->project('Pilot', '50');
        $this->rate($pilot, 95_000);

        $crawler = $this->client->request('GET', '/time/budgets');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('50 h', $crawler->filter('[data-time-budgets] tbody')->text());
        self::assertStringNotContainsString('Left to invoice', $crawler->filter('[data-time-budgets] thead')->text());
        self::assertStringNotContainsString('950', $crawler->filter('[data-time-budgets]')->text());
    }

    private function signIn(Role $role): void
    {
        $browser = new SignedInBrowser($this->client, $this->em);
        $browser->seed(role: $role);
        $browser->signIn();
    }

    private function project(string $name, string $hours): string
    {
        $crawler = $this->client->request('GET', '/projects/new');
        $this->client->submit($crawler->filter('#project-form')->form(['name' => $name]));
        self::assertResponseStatusCodeSame(303);
        $id = $this->em->getConnection()->fetchOne('SELECT id FROM project WHERE name = ?', [$name]);
        self::assertIsString($id);
        $form = $this->client->request('GET', '/projects/'.$id.'/budget/changes/new')->filter('#budget-change-form')->form();
        $form['hours'] = $hours;
        $this->client->submit($form);
        self::assertResponseRedirects('/projects/'.$id.'?tab=budget');

        return $id;
    }

    private function logged(string $projectId, int $minutes): void
    {
        $project = $this->em->find(Project::class, $projectId) ?? throw new \LogicException('Project.');
        $person = $this->em->getRepository(Membership::class)->findOneBy([]) ?? throw new \LogicException('Membership.');
        $this->em->persist(TimeEntry::logged($project, null, $person, new \DateTimeImmutable('2026-11-02'), $minutes, null, null, '', false, $person->user()->id(), new \DateTimeImmutable()));
        $this->em->flush();
    }

    private function rate(string $projectId, int $minor): void
    {
        // The counting kept makes the project's settings, whose rate an owner sets.
        $form = $this->client->request('GET', '/projects/'.$projectId.'/budget/counting')->filter('#budget-counting-form')->form();
        $form['counting'] = 'billable';
        $this->client->submit($form);
        $this->em->getConnection()->executeStatement('UPDATE project_time_setting SET hourly_rate_minor = ?, hourly_rate_currency = ? WHERE project_id = ?', [$minor, 'CZK', $projectId]);
    }
}
