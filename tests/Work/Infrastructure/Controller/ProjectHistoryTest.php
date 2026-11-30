<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Work\Infrastructure\Controller;

use Doctrine\ORM\EntityManagerInterface;
use Foresi\Audit\Domain\ActorKind;
use Foresi\Audit\Domain\AuditAction;
use Foresi\Audit\Domain\AuditEntry;
use Foresi\Identity\Domain\Membership;
use Foresi\Identity\Domain\Role;
use Foresi\Identity\Domain\User;
use Foresi\Tests\Identity\Support\IdentityFixtures;
use Foresi\Tests\Identity\Support\SignedInBrowser;
use Foresi\Tests\Shared\Fixtures\Field\FixtureNoteFields;
use Foresi\Tests\Shared\Fixtures\Field\LentFields;
use Foresi\Work\Contract\Field\ProjectExtension;
use Foresi\Work\Domain\Project;
use Foresi\Work\Domain\ProjectStatus;
use Foresi\Work\Domain\ProjectVisibility;
use Foresi\Work\Domain\Section;
use Foresi\Work\Domain\Task;
use Foresi\Work\Domain\WorkflowTemplate;
use Foresi\Work\Domain\WorkShare;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * The History tab of a project: its built-in fields by their labels and its custom
 * fields (ADR 0045) by the labels of their definitions, to whom sees the project. A
 * guest gets neither a custom field closed to guests nor who sees the project.
 */
final class ProjectHistoryTest extends WebTestCase
{
    private const string GUEST = 'guest@example.com';
    private const array FRAME = ['HTTP_TURBO_FRAME' => 'project-section-history'];

    private KernelBrowser $client;
    private SignedInBrowser $browser;
    private EntityManagerInterface $em;
    private User $user;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->em = self::getContainer()->get('doctrine.orm.entity_manager');
        $this->browser = new SignedInBrowser($this->client, $this->em);
        LentFields::lend(self::getContainer(), ProjectExtension::RECORD);
        $this->user = $this->browser->seed();
        $this->browser->signIn();
    }

    public function testTheTabIsTheLastOneAndLoadsTheHistoryInItsFrame(): void
    {
        $page = '/projects/'.$this->project('Website')->id();

        $crawler = $this->client->request('GET', $page.'?tab=history');

        self::assertResponseIsSuccessful();
        self::assertSame('History', trim($crawler->filter('[data-project-tabs] a')->last()->text()));
        self::assertSame($page.'/history', $crawler->filter('[data-project-section="history"] turbo-frame#project-section-history')->attr('src'));

        $crawler = $this->client->request('GET', $page.'/history', server: self::FRAME);
        self::assertResponseIsSuccessful();
        self::assertSame(['Example Company: Created the project'], $this->texts($crawler->filter('turbo-frame#project-section-history')));
        self::assertStringNotContainsString('<html', (string) $this->client->getResponse()->getContent());

        // Without a frame, or with one no tab has, it is a page that leads back to the project.
        foreach ([[], ['HTTP_TURBO_FRAME' => '1 "x"']] as $server) {
            $crawler = $this->client->request('GET', $page.'/history', server: $server);
            self::assertCount(1, $crawler->filter('main [data-project-history]'));
            self::assertCount(1, $crawler->filter('main header nav a[href="'.$page.'"]'));
            self::assertCount(0, $crawler->filter('main turbo-frame[id^="project-section"]'));
        }
    }

    public function testBuiltInAndCustomFieldsAreToldByTheirLabelsInTheLanguageOfThePerson(): void
    {
        $project = $this->project('Website');
        $project->rename('New website');
        $project->describe('The new one.');
        $project->adoptWorkflow(WorkflowTemplate::Development);
        $project->changeVisibility(ProjectVisibility::Chosen);
        $this->em->flush();
        $this->entry($project, FixtureNoteFields::class, ['size' => [null, 'large'], 'code' => ['A', 'B']], '2030-01-01 10:00:00');
        $this->entry($project, Project::class, ['client' => [null, 'a']], '2030-01-02 10:00:00');
        $this->entry($project, FixtureNoteFields::class, ['seats' => [1, 2]], '2030-01-02 10:00:00');

        self::assertSame([
            'Example Company: Changed Client, test.field.seats',
            'Example Company: Changed test.field.size, test.field.code',
            'Example Company: Changed Name, Description, Workflow, Who sees the project',
            'Example Company: Created the project',
        ], $this->texts($this->history($project)));

        $this->em->find(User::class, $this->user->id())?->changeLocale('cs');
        $this->em->flush();
        self::assertSame([
            'Example Company: Změna: Klient, test.field.seats',
            'Example Company: Změna: test.field.size, test.field.code',
            'Example Company: Změna: Název, Popis, Postup, Kdo projekt vidí',
            'Example Company: Projekt založen',
        ], $this->texts($this->history($project)));
    }

    public function testArchivingAndRestoringAreToldAndAChangeByNobodyIsTheSystems(): void
    {
        $project = $this->project('Website');
        $project->archive(new \DateTimeImmutable());
        $this->em->flush();
        $project->restore();
        $this->em->flush();
        $this->entry($project, Project::class, ['name' => ['A', 'B']], '2030-01-01 10:00:00', null);

        self::assertSame(['System: Changed Name', 'Example Company: Restored the project', 'Example Company: Archived the project', 'Example Company: Created the project'], $this->texts($this->history($project)));
    }

    public function testItsSectionsStatusesSharesAndTasksAreNotTold(): void
    {
        $project = $this->project('Website');
        $this->shareSection($project);
        $section = $this->em->getRepository(Section::class)->findOneBy(['name' => 'Shared with client']);
        self::assertInstanceOf(Section::class, $section);
        $section->rename('Renamed section');
        $this->firstStatus($project)->rename('Renamed status');
        $this->em->flush();

        self::assertSame(['Example Company: Created the project'], $this->texts($this->history($project)));
    }

    public function testAGuestWithOneSectionSharedSeesTheHistoryWithoutWhatIsHiddenFromThem(): void
    {
        $project = $this->project('Website');
        $this->shareSection($project);
        $page = '/projects/'.$project->id();
        $this->entry($project, FixtureNoteFields::class, ['size' => [null, 'large'], 'code' => ['A', 'B']], '2030-01-01 10:00:00');
        // Steps of hidden fields alone, and of who sees the project.
        $this->entry($project, FixtureNoteFields::class, ['code' => ['B', 'C']], '2030-01-02 10:00:00');
        $this->entry($project, Project::class, ['visibility' => ['organisation', 'chosen']], '2030-01-03 10:00:00');
        $this->entry($project, Project::class, ['name' => ['A', 'B'], 'visibility' => ['chosen', 'organisation']], '2030-01-04 10:00:00');
        $this->signInAsGuest();

        $crawler = $this->client->request('GET', $page.'?tab=history');
        self::assertResponseIsSuccessful();
        self::assertSame($page.'/history', $crawler->filter('turbo-frame#project-section-history')->attr('src'));
        $told = [
            'Example Company: Changed Name',
            'Example Company: Changed test.field.size',
            'Example Company: Created the project',
        ];
        self::assertSame($told, $this->texts($this->client->request('GET', $page.'/history', server: self::FRAME)));
        $crawler = $this->history($project);
        self::assertSame($told, $this->texts($crawler));
        // Every link of its header leads where the guest may go.
        foreach ($crawler->filter('main header nav a')->each(static fn (Crawler $link): string => (string) $link->attr('href')) as $href) {
            $this->client->request('GET', $href);
            self::assertResponseIsSuccessful($href);
        }
    }

    public function testAProjectNotSharedWithAGuestIsNotFound(): void
    {
        $hidden = $this->project('Hidden');
        // A task shared on its own gives the name of the project, never its history.
        $office = $this->project('Office move');
        $task = new Task($office, 'Sign the lease', $this->firstStatus($office), 0, $this->user->id(), new \DateTimeImmutable());
        $this->em->persist($task);
        $guest = $this->guest();
        $this->em->persist(WorkShare::of($task, $guest, new \DateTimeImmutable()));
        $this->em->flush();
        $this->signInAsGuest();

        foreach ([$hidden, $office] as $project) {
            foreach ([[], self::FRAME] as $server) {
                $this->client->request('GET', '/projects/'.$project->id().'/history', server: $server);
                self::assertResponseStatusCodeSame(404);
            }
        }
    }

    public function testAnUnknownProjectIsNotFound(): void
    {
        $this->client->request('GET', '/projects/0192f1a4-0000-7000-8000-00000000dead/history');
        self::assertResponseStatusCodeSame(404);
    }

    private function project(string $name): Project
    {
        $this->client->submit($this->client->request('GET', '/projects/new')->filter('#project-form')->form(['name' => $name]));

        return $this->em->getRepository(Project::class)->findOneBy(['name' => $name]) ?? throw new \LogicException('Project.');
    }

    private function firstStatus(Project $project): ProjectStatus
    {
        return $this->em->getRepository(ProjectStatus::class)->findOneBy(['project' => $project], ['position' => 'ASC']) ?? throw new \LogicException('Status.');
    }

    private function shareSection(Project $project): void
    {
        $section = new Section($project, 'Shared with client', 0);
        $this->em->persist($section);
        $this->em->persist(WorkShare::of($section, $this->guest(), new \DateTimeImmutable()));
        $this->em->flush();
    }

    private function guest(): Membership
    {
        $user = $this->browser->fixtures->user(self::GUEST);
        $this->browser->fixtures->join($user, Role::Guest);

        return $this->em->getRepository(Membership::class)->findOneBy(['user' => $user->id()]) ?? throw new \LogicException('Membership.');
    }

    private function signInAsGuest(): void
    {
        $this->client->getCookieJar()->clear();
        $this->client->submit($this->client->request('GET', '/login')->filter('form button[type="submit"]')->form(['_username' => self::GUEST, '_password' => IdentityFixtures::PASSWORD]));
    }

    /**
     * A change of the project or of its custom fields, as the extension of a module
     * records it: the lent ones are kept under their own test-only record.
     *
     * @param class-string                $class
     * @param array<string, array<mixed>> $changes
     */
    private function entry(Project $project, string $class, array $changes, string $at, ?string $user = ''): void
    {
        $this->em->persist(new AuditEntry($class, $project->id(), AuditAction::Updated, $changes, '' === $user ? $this->user->id() : $user, ActorKind::User, new \DateTimeImmutable($at), null, Project::class, $project->id()));
        $this->em->flush();
    }

    private function history(Project $project): Crawler
    {
        $crawler = $this->client->request('GET', '/projects/'.$project->id().'/history');
        self::assertResponseIsSuccessful();

        return $crawler;
    }

    /**
     * @return list<string>
     */
    private function texts(Crawler $crawler): array
    {
        return $crawler->filter('[data-project-history] li > span')->each(static fn (Crawler $text): string => trim($text->text()));
    }
}
