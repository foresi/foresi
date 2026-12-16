<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Work\Infrastructure\Controller;

use Doctrine\ORM\EntityManagerInterface;
use Foresi\Attachment\Domain\Attachment;
use Foresi\Identity\Domain\Membership;
use Foresi\Identity\Domain\Role;
use Foresi\Identity\Domain\User;
use Foresi\Shared\Domain\Id;
use Foresi\Tags\Domain\Tag;
use Foresi\Tags\Domain\TagColour;
use Foresi\Tags\Domain\TagLink;
use Foresi\Tests\Identity\Support\SignedInBrowser;
use Foresi\Tests\Shared\Support\NeedsTags;
use Foresi\Tests\Ui\Support\ListPageAssertions;
use Foresi\Ui\Contract\Dialog\DialogRequest;
use Foresi\Work\Application\View\SubtaskLists;
use Foresi\Work\Domain\Priority;
use Foresi\Work\Domain\Project;
use Foresi\Work\Domain\ProjectStatus;
use Foresi\Work\Domain\Section;
use Foresi\Work\Domain\Task;
use Foresi\Work\Domain\TaskComment;
use Foresi\Work\Domain\TaskWatcher;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * The task page: what the task is, its subtasks and its discussion, and each
 * property saved on its own form.
 */
final class TaskControllerTest extends WebTestCase
{
    use NeedsTags;

    use ListPageAssertions;

    private KernelBrowser $client;
    private SignedInBrowser $browser;
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->em = self::getContainer()->get('doctrine.orm.entity_manager');
        $this->browser = new SignedInBrowser($this->client, $this->em);
    }

    public function testThePageShowsTheTaskItsSubtasksItsDetailsAndItsActivity(): void
    {
        $this->signIn();
        $project = $this->seed();

        $crawler = $this->client->request('GET', '/tasks/'.$this->taskId('Wireframes'));

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('main h1', 'Wireframes');
        self::assertSame("Three options.\nAnd a fourth.", $crawler->filter('[data-task-description]')->text(normalizeWhitespace: false));
        self::assertSame(['Logo'], $crawler->filter('[data-task-subtasks] tbody tr td:first-child [data-row-link]')->each(static fn (Crawler $cell): string => trim($cell->text())));
        $open = $crawler->filter('main a[data-subtask-new-open]');
        self::assertSame('/tasks/'.$this->taskId('Wireframes').'/subtasks/new', $open->attr('href'));
        self::assertNotNull($open->attr('data-dialog'));
        self::assertSame('New subtask', trim($open->text()));
        // The title's field waits, hidden, until the title is clicked.
        self::assertNotNull($crawler->filter('main form[data-page-title-form]')->attr('hidden'));
        self::assertSame('In progress', trim($crawler->filter('#task-status option[selected]')->text()));
        self::assertSame('Example Company', trim($crawler->filter('#task-responsible option[selected]')->text()));
        self::assertSame(['Nobody', 'Example Company', 'Jana Example'], $crawler->filter('#task-responsible option')->each(static fn (Crawler $option): string => trim($option->text())));
        self::assertSame('High', trim($crawler->filter('#task-priority option[selected]')->text()));
        self::assertSame('Design', trim($crawler->filter('#task-section option[selected]')->text()));
        self::assertSame(new \DateTimeImmutable('-3 days')->format('Y-m-d'), $crawler->filter('#task-due')->attr('value'));
        if (self::tagsInstalled()) {
            self::assertSelectorTextContains('[data-task-tags]', 'Design');
        }
        self::assertSame('/projects/'.$project, $crawler->filter('[data-task-project]')->attr('href'));
        self::assertSelectorTextContains('[data-task-created]', 'Created by Example Company');
        self::assertCount(7, $crawler->filter('[data-task-details] noscript'));
        // The responsible person is a picker whose rows submit the form; the other properties save on change.
        self::assertCount(6, $crawler->filter('[data-task-details] form[data-controller="autosubmit"]'));
        self::assertStringContainsString('Example Company', $crawler->filter('[data-task-property="responsible"] [data-person-picker-trigger]')->text());
        self::assertSame('EC', trim($crawler->filter('[data-task-property="responsible"] [data-person-picker-trigger] [data-avatar]')->text()));
        self::assertSame(['Nobody', 'Example Company', 'Jana Example'], $crawler->filter('[data-task-property="responsible"] [role=menu] button[name=responsible] .truncate')->each(static fn (Crawler $row): string => trim($row->text())));
        self::assertSame('Example Company', trim($crawler->filter('[data-task-property="responsible"] [role=menu] button[aria-checked=true] .truncate')->text()));
        self::assertSelectorTextContains('[data-task-history]', 'Created the task');

        $this->client->request('GET', '/tasks/01900000-0000-7000-8000-000000000000');
        self::assertResponseStatusCodeSame(404);
    }

    public function testThePhotoOfAPersonShowsOnEveryAvatarOfTheirsAndThoseWithoutKeepTheInitials(): void
    {
        $this->signIn();
        $project = $this->seed();
        $id = $this->taskId('Wireframes');
        $this->janaComments($id);
        $src = $this->scoped(function () use ($id): string {
            $me = $this->em->getRepository(Membership::class)->findOneBy(['role' => Role::Owner]) ?? throw new \LogicException('Membership.');
            $task = $this->em->find(Task::class, $id) ?? throw new \LogicException('Task.');
            $me->user()->changePhoto();
            $this->em->persist(new TaskWatcher($task, $me));
            $this->em->persist(new TaskComment($task, $me, 'Mine.', false, new \DateTimeImmutable()));
            $this->em->flush();

            return '/people/'.$me->user()->id().'/photo?v='.$me->user()->photoVersion();
        });

        $crawler = $this->client->request('GET', '/tasks/'.$id);
        self::assertResponseIsSuccessful();
        self::assertSame($src, $crawler->filter('[data-task-property="responsible"] [data-person-picker-trigger] img[data-avatar-photo]')->attr('src'));
        self::assertSame($src, $crawler->filter('[data-task-watchers] img[data-avatar-photo]')->attr('src'));
        $comments = $crawler->filter('[data-comment]');
        self::assertCount(2, $comments);
        self::assertSame([$src], $comments->filter('img[data-avatar-photo]')->each(static fn (Crawler $img): string => (string) $img->attr('src')));
        // Jana has no photo: her comment keeps her initials, on the colour of her user id.
        self::assertSame(['JE', ''], $comments->filter('[data-avatar]')->each(static fn (Crawler $avatar): string => trim($avatar->text())));

        $crawler = $this->client->request('GET', '/projects/'.$project);
        self::assertSame($src, $crawler->filter('table img[data-avatar-photo]')->first()->attr('src'));
        $crawler = $this->client->request('GET', '/projects/'.$project.'/board');
        self::assertSame($src, $crawler->filter('[data-board-card] img[data-avatar-photo]')->first()->attr('src'));
    }

    public function testEachPropertySavesOnItsOwnAndTheActivityTellsIt(): void
    {
        $this->signIn();
        $project = $this->seed();
        $id = $this->taskId('Wireframes');
        $done = $this->statusId($project, 'Done');
        $jana = $this->membershipId('jana@example.com');
        $build = $this->sectionId($project, 'Build');

        foreach ([
            'status' => ['status' => $done],
            'responsible' => ['responsible' => $jana],
            'due' => ['due' => '2026-12-24'],
            'priority' => ['priority' => 'urgent'],
            'section' => ['section' => $build],
        ] as $property => $values) {
            $crawler = $this->client->request('GET', '/tasks/'.$id);
            $this->client->submit($crawler->filter('[data-task-property="'.$property.'"]')->form($values));
            self::assertResponseStatusCodeSame(303, $property);
            self::assertResponseRedirects('/tasks/'.$id);
        }

        $row = $this->em->getConnection()->fetchAssociative('SELECT status_id, responsible_id, due_on, priority, section_id FROM task WHERE id = ?', [$id]);
        self::assertSame(['status_id' => $done, 'responsible_id' => $jana, 'due_on' => '2026-12-24', 'priority' => Priority::Urgent->value, 'section_id' => $build], $row);

        $crawler = $this->client->request('GET', '/tasks/'.$id);
        $history = $crawler->filter('[data-task-history] li')->each(static fn (Crawler $item): string => trim($item->text()));
        self::assertStringContainsString('Example Company: Changed Section', implode("\n", $history));
        self::assertStringContainsString('Status In progress → Done', implode("\n", $history));
        self::assertStringContainsString('Responsible Example Company → Jana Example', implode("\n", $history));
        self::assertStringContainsString('Due date '.new \DateTimeImmutable('-3 days')->format('Y-m-d').' → 2026-12-24', implode("\n", $history));
        self::assertStringContainsString('Priority High → Urgent', implode("\n", $history));
        // The person given the task follows it.
        self::assertSelectorTextContains('[data-task-watchers]', 'Jana Example');

        // The clear button takes the date away, the section goes back to none.
        $this->client->submit($crawler->filter('[data-task-property="due"] button[name="clear"]')->form());
        $crawler = $this->client->followRedirect();
        $this->client->submit($crawler->filter('[data-task-property="section"]')->form(['section' => '']));
        self::assertSame(['due_on' => null, 'section_id' => null], $this->em->getConnection()->fetchAssociative('SELECT due_on, section_id FROM task WHERE id = ?', [$id]));
        $this->client->request('GET', '/tasks/'.$id);
        self::assertSelectorTextContains('[data-task-history]', 'Due date 2026-12-24 → not set');
    }

    public function testTheTitleIsEditedInPlaceAndMustNotBeEmpty(): void
    {
        $this->signIn();
        $this->seed();
        $id = $this->taskId('Wireframes');

        // The title in the header and its form are both on the page; the form opens in place.
        $crawler = $this->client->request('GET', '/tasks/'.$id);
        $header = $crawler->filter('main header [data-page-title-edit]');
        self::assertSame('Wireframes', $header->filter('h1')->text());
        self::assertNull($header->filter('h1')->attr('hidden'));
        self::assertSame('/tasks/'.$id.'?edit=title', $header->filter('a[data-page-title-pencil]')->attr('href'));
        self::assertSame('Edit title', $header->filter('a[data-page-title-pencil]')->attr('aria-label'));
        self::assertNull($header->filter('a[data-page-title-pencil]')->attr('hidden'));
        self::assertNotNull($header->filter('form[data-page-title-form]')->attr('hidden'));
        self::assertNull($header->filter('#title')->attr('autofocus'));
        self::assertSame('Wireframes', $header->filter('#title')->attr('value'));
        self::assertCount(0, $crawler->filter('[data-page-actions] [data-task-edit-title]'));

        // Without JavaScript the pencil opens the same form on the page.
        $crawler = $this->client->request('GET', '/tasks/'.$id.'?edit=title');
        $header = $crawler->filter('main header [data-page-title-edit]');
        self::assertNotNull($header->filter('h1')->attr('hidden'));
        self::assertNull($header->filter('form[data-page-title-form]')->attr('hidden'));
        self::assertNotNull($header->filter('#title')->attr('autofocus'));
        self::assertSame('/tasks/'.$id, $header->filter('a[data-page-title-cancel]')->attr('href'));

        $crawler = $this->client->submit($crawler->filter('[data-page-title-form]')->form(['title' => '  ']));
        self::assertResponseStatusCodeSame(422);
        self::assertSame('Enter the title of the task.', trim($crawler->filter('#title-error')->text()));
        self::assertSame('true', $crawler->filter('#title')->attr('aria-invalid'));

        $crawler = $this->client->submit($crawler->filter('[data-page-title-form]')->form(['title' => str_repeat('a', Task::MAX_TITLE_LENGTH + 1)]));
        self::assertResponseStatusCodeSame(422);
        self::assertSame('Enter a name that is not too long.', trim($crawler->filter('#title-error')->text()));

        $this->client->submit($crawler->filter('[data-page-title-form]')->form(['title' => 'Wireframes v2']));
        self::assertResponseRedirects('/tasks/'.$id);
        $this->client->followRedirect();
        self::assertSelectorTextContains('main h1', 'Wireframes v2');
        self::assertSelectorTextContains('[data-task-history]', 'Changed Title');
    }

    public function testTheSubtasksAreAListWithViewsThatKeepsTheTasksAddress(): void
    {
        self::assertListWithViews(self::getContainer()->get(SubtaskLists::class), 'work.subtasks', ['title', 'done', 'responsible', 'due'], ['all' => false]);
        $this->signIn();
        $this->seed();
        $path = '/tasks/'.$this->taskId('Wireframes');

        $crawler = $this->client->request('GET', $path.'?activity=comments');
        self::assertListTable($crawler, '[data-task-subtasks]', ['activity' => 'comments', 'widths' => '']);
        self::assertSame('comments', $crawler->filter('[data-task-subtasks] form[role="search"] input[name="activity"]')->attr('value'));

        $subtasks = static fn (Crawler $page): array => $page->filter('[data-task-subtasks] tbody tr [data-row-link]')->each(static fn (Crawler $cell): string => trim($cell->text()));
        self::assertSame(['Logo'], $subtasks(self::applyBuilder($this->client, $path.'?activity=comments', 'title', 'Log')));
        self::assertSame('comments', self::queryOf($this->client->getRequest()->getUri())['activity']);
        self::assertSame([], $subtasks($this->client->request('GET', $path.'?q=Nothing')));
        self::assertSelectorTextContains('[data-task-subtasks]', 'Nothing matches the filter');
    }

    public function testARowOpensTheTaskInTheSheetWhereItsTitleAndPropertiesChangeInPlace(): void
    {
        $this->signIn();
        $this->seed();
        $id = $this->taskId('Wireframes');
        $sheet = ['HTTP_X_FORESI_DIALOG' => 'sheet'];

        $crawler = $this->client->request('GET', '/tasks/'.$id, server: $sheet);
        self::assertResponseIsSuccessful();
        $record = $crawler->filter('dialog#sheet-page[data-overlay-record]');
        self::assertCount(1, $record);
        self::assertCount(0, $crawler->filter('main'));
        // The title changes in the sheet's header, as on the page; the focus starts on it.
        $title = $record->filter('header [data-page-title-edit]');
        self::assertSame('Wireframes', $title->filter('h2#sheet-page-title')->text());
        self::assertNotNull($title->filter('h2#sheet-page-title')->attr('autofocus'));
        self::assertSame('/tasks/'.$id.'?edit=title', $title->filter('a[data-page-title-pencil]')->attr('href'));
        self::assertSame('/tasks/'.$id, $record->filter('[data-overlay-page]')->attr('href'));
        self::assertCount(1, $record->filter('[data-overlay-actions] [data-task-menu]'));
        // A subtask opens in the same sheet.
        self::assertCount(1, $record->filter('[data-task-subtasks][data-in-place] [data-row-link]'));

        // A saved change answers with the task again, which the sheet loads in place.
        $this->client->submit($title->filter('form[data-page-title-form]')->form(['title' => 'Wireframes v3']), [], $sheet);
        self::assertSame(['location' => '/tasks/'.$id], json_decode((string) $this->client->getResponse()->getContent(), true));
        $crawler = $this->client->request('GET', '/tasks/'.$id, server: $sheet);
        self::assertSame('Wireframes v3', $crawler->filter('dialog#sheet-page h2#sheet-page-title')->text());
    }

    public function testTheDescriptionIsEditedInPlaceAndKeepsItsLines(): void
    {
        $this->signIn();
        $this->seed();
        $id = $this->taskId('Brief');

        // The text and its form are both on the page; the form opens in place, or by the link without JavaScript.
        $crawler = $this->client->request('GET', '/tasks/'.$id);
        self::assertNotNull($crawler->filter('form[data-task-description-form]')->attr('hidden'));
        self::assertSame('/tasks/'.$id.'?edit=description#task-description-title', $crawler->filter('a[data-task-edit-description]')->attr('href'));
        self::assertSame('Edit description', $crawler->filter('a[data-task-edit-description]')->attr('aria-label'));
        self::assertNull($crawler->filter('a[data-task-edit-description]')->attr('hidden'));
        self::assertNull($crawler->filter('#description')->attr('autofocus'));
        $crawler = $this->client->request('GET', '/tasks/'.$id.'?edit=description');
        self::assertNull($crawler->filter('form[data-task-description-form]')->attr('hidden'));
        self::assertNotNull($crawler->filter('a[data-task-edit-description]')->attr('hidden'));
        self::assertNotNull($crawler->filter('#description')->attr('autofocus'));
        $this->client->submit($crawler->filter('[data-task-description-form]')->form(['description' => "<b>One</b>\nTwo"]));
        self::assertResponseRedirects('/tasks/'.$id);
        $crawler = $this->client->followRedirect();

        self::assertSame("<b>One</b>\nTwo", $crawler->filter('[data-task-description]')->text(normalizeWhitespace: false));
        self::assertCount(0, $crawler->filter('[data-task-description] b'));
    }

    public function testTheDescriptionIsShownAsMarkdown(): void
    {
        $this->signIn();
        $this->seed();
        $id = $this->taskId('Brief');

        $crawler = $this->client->request('GET', '/tasks/'.$id.'?edit=description');
        $this->client->submit($crawler->filter('[data-task-description-form]')->form(['description' => "# Scope\n\n- [x] **Draft**\n- [ ] [Review](javascript:alert(1))"]));
        $crawler = $this->client->followRedirect();

        $description = $crawler->filter('[data-task-description]');
        self::assertSame('Scope', $description->filter('h3')->text());
        self::assertSame('Draft', $description->filter('li strong')->text());
        self::assertCount(1, $description->filter('input[type=checkbox][checked][disabled]'));
        self::assertCount(0, $description->filter('a[href]'));
    }

    public function testThePickerOfTheTaskPageListsEveryTagTicksTheTasksAndOffersTheStaffToCreate(): void
    {
        self::needsTags();
        $this->signIn();
        $this->seed();
        $id = $this->taskId('Wireframes');
        $crawler = $this->client->request('GET', '/tasks/'.$id);
        $picker = $crawler->filter('[data-task-tags] form[data-multi-select]');

        self::assertSame('/tasks/'.$id.'/tags', $picker->attr('action'));
        self::assertSame('dialog', $picker->filter('#task-tags-popup')->attr('role'));
        self::assertSame('true', $picker->filter('[role="listbox"]')->attr('aria-multiselectable'));
        self::assertSame(['Design', 'Urgent'], $picker->filter('[role="option"][data-value]')->each(static fn (Crawler $option): string => (string) $option->attr('data-label')));
        self::assertSame('true', $picker->filter('[role="option"][data-label="Design"]')->attr('aria-selected'));
        self::assertSame('false', $picker->filter('[role="option"][data-label="Urgent"]')->attr('aria-selected'));
        self::assertCount(1, $picker->filter('input[type="checkbox"][name="tags[]"][checked]'));
        self::assertCount(1, $picker->filter('input[type="hidden"][name="create"]'));
        self::assertSame('Create tag “{name}”', $picker->attr('data-multi-select-create-label-value'));
    }

    public function testTheStaffCreateATagByItsNameInTheNextFreeColourAndItIsTickedWithTheOthers(): void
    {
        self::needsTags();
        $this->signIn();
        $this->seed();
        $id = $this->taskId('Wireframes');
        $crawler = $this->client->request('GET', '/tasks/'.$id);
        $form = $crawler->filter('form[data-multi-select]')->form();
        $form['create'] = '  Client  ';
        $this->client->submit($form);

        self::assertResponseRedirects('/tasks/'.$id);
        $crawler = $this->client->followRedirect();
        self::assertSame(['Client', 'Design'], $crawler->filter('[data-task-tags] li')->each(static fn (Crawler $tag): string => trim($tag->text())));
        self::assertSame(1, $this->rows("SELECT COUNT(*) FROM tags_tag WHERE name = 'Client' AND colour = 'blue'", []));
    }

    public function testANameTakenWhateverItsCaseTicksThatTag(): void
    {
        self::needsTags();
        $this->signIn();
        $this->seed();
        $id = $this->taskId('Wireframes');
        $crawler = $this->client->request('GET', '/tasks/'.$id);
        $form = $crawler->filter('form[data-multi-select]')->form();
        $form['create'] = 'urgent';
        $this->client->submit($form);

        $crawler = $this->client->followRedirect();
        self::assertSame(['Design', 'Urgent'], $crawler->filter('[data-task-tags] li')->each(static fn (Crawler $tag): string => trim($tag->text())));
        self::assertSame(2, $this->rows('SELECT COUNT(*) FROM tags_tag', []), 'no second tag of the name');
    }

    public function testTheTagsAreTickedInADialogAndSavedTogether(): void
    {
        self::needsTags();
        $this->signIn();
        $this->seed();
        $id = $this->taskId('Wireframes');
        $crawler = $this->client->request('GET', '/tasks/'.$id);
        self::assertSame('/tasks/'.$id.'/tags', $crawler->filter('[data-task-tags] form[data-multi-select] a')->attr('href'));

        $crawler = $this->client->request('GET', '/tasks/'.$id.'/tags', server: ['HTTP_'.str_replace('-', '_', strtoupper(DialogRequest::HEADER)) => '1']);
        self::assertResponseIsSuccessful();
        self::assertCount(2, $crawler->filter('dialog#dialog-page input[name="tags[]"]'));

        $crawler = $this->client->request('GET', '/tasks/'.$id.'/tags');
        $form = $crawler->filter('#task-tags-form')->form();
        $checkboxes = $form['tags'];
        self::assertIsArray($checkboxes);
        foreach ($checkboxes as $checkbox) {
            self::assertInstanceOf(\Symfony\Component\DomCrawler\Field\ChoiceFormField::class, $checkbox);
            $checkbox->hasValue() ? $checkbox->untick() : $checkbox->tick();
        }
        $this->client->submit($form);

        self::assertResponseRedirects('/tasks/'.$id);
        $crawler = $this->client->followRedirect();
        self::assertSame('Urgent', trim($crawler->filter('[data-task-tags] li')->text()));
        self::assertSelectorTextContains('[data-task-history]', 'Tag added: Urgent');
        self::assertSelectorTextContains('[data-task-history]', 'Tag removed: Design');
    }

    public function testIWatchAndStopWatchingAndAddAnotherWatcher(): void
    {
        $this->signIn();
        $this->seed();
        $id = $this->taskId('Brief');

        $crawler = $this->client->request('GET', '/tasks/'.$id);
        self::assertSelectorTextContains('[data-task-watchers]', 'Nobody watches the task.');
        $this->client->submit($crawler->filter('form[data-task-watch]')->form());
        $crawler = $this->client->followRedirect();
        self::assertSame('Stop watching', trim($crawler->filter('form[data-task-watch] button')->text()));
        self::assertSame(['Example Company'], $crawler->filter('[data-task-watchers] li')->each(static fn (Crawler $item): string => trim($item->filter('span')->eq(1)->text())));

        $this->client->submit($crawler->filter('[data-task-property="watchers"]')->form(['person' => $this->membershipId('jana@example.com')]));
        $crawler = $this->client->followRedirect();
        self::assertSame(['Example Company', 'Jana Example'], $crawler->filter('[data-task-watchers] li')->each(static fn (Crawler $item): string => trim($item->filter('span')->eq(1)->text())));
        // Nobody is left to add.
        self::assertCount(0, $crawler->filter('[data-task-property="watchers"]'));

        $this->client->submit($crawler->filter('form[data-task-watch]')->form());
        $crawler = $this->client->followRedirect();
        self::assertSame('Watch', trim($crawler->filter('form[data-task-watch] button')->text()));
        self::assertSelectorTextContains('[data-task-history]', 'Watcher removed: Example Company');
    }

    public function testTheDialogAddsASubtaskInTheSectionOfItsTaskAndComesBackToTheSubtasks(): void
    {
        $this->signIn();
        $this->seed();
        $id = $this->taskId('Wireframes');
        $dialog = ['HTTP_'.str_replace('-', '_', strtoupper(DialogRequest::HEADER)) => '1'];

        $crawler = $this->client->request('GET', '/tasks/'.$id.'/subtasks/new', server: $dialog);
        self::assertResponseIsSuccessful();
        $form = $crawler->filter('dialog#dialog-page form#subtask-new-form');
        self::assertCount(1, $form);
        self::assertCount(1, $form->filter('input[name="title"]'));
        self::assertCount(0, $form->filter('select'));
        $this->client->submit($form->form(['title' => '  Icons ']), serverParameters: $dialog);

        self::assertSame(['location' => '/tasks/'.$id.'#task-subtasks-title'], json_decode((string) $this->client->getResponse()->getContent(), true));
        $crawler = $this->client->request('GET', '/tasks/'.$id);
        self::assertSame(['Logo', 'Icons'], $crawler->filter('[data-task-subtasks] tbody tr td:first-child [data-row-link]')->each(static fn (Crawler $cell): string => trim($cell->text())));
        self::assertSelectorTextContains('main', 'The subtask “Icons” is added.');
        self::assertSame(
            ['parent_id' => $id, 'section_id' => $this->sectionId($this->projectId('Website'), 'Design')],
            $this->em->getConnection()->fetchAssociative('SELECT parent_id, section_id FROM task WHERE title = ?', ['Icons']),
        );
    }

    public function testWithoutJavaScriptTheSubtaskDialogIsAPageThatNeedsATitle(): void
    {
        $this->signIn();
        $this->seed();
        $id = $this->taskId('Wireframes');

        $crawler = $this->client->request('GET', '/tasks/'.$id.'/subtasks/new');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('main h1', 'New subtask');

        $crawler = $this->client->submit($crawler->filter('#subtask-new-form')->form(['title' => '  ']));
        self::assertResponseStatusCodeSame(422);
        self::assertSame('Enter the title of the task.', trim($crawler->filter('#subtask-new-title-error')->text()));
        self::assertSelectorTextContains('[data-error-summary]', 'Title: Enter the title of the task.');

        $long = str_repeat('a', 501);
        $crawler = $this->client->submit($crawler->filter('#subtask-new-form')->form(['title' => $long]));
        self::assertResponseStatusCodeSame(422);
        self::assertSame('Enter a name that is not too long.', trim($crawler->filter('#subtask-new-title-error')->text()));
        self::assertSame($long, $crawler->filter('#subtask-new-title')->attr('value'));

        $this->client->submit($crawler->filter('#subtask-new-form')->form(['title' => 'Icons']));
        self::assertResponseStatusCodeSame(303);
        self::assertResponseRedirects('/tasks/'.$id.'#task-subtasks-title');
        self::assertSame(4, $this->rows('SELECT COUNT(*) FROM task', []));
    }

    public function testASubtaskLinksToItsParentAndTakesNoSubtaskOfItsOwn(): void
    {
        $this->signIn();
        $this->seed();
        $logo = $this->taskId('Logo');

        $crawler = $this->client->request('GET', '/tasks/'.$logo);

        self::assertSame('Wireframes', trim($crawler->filter('nav a[href="/tasks/'.$this->taskId('Wireframes').'"]')->text()));
        self::assertCount(0, $crawler->filter('[data-task-subtasks]'));
        self::assertCount(0, $crawler->filter('[data-task-property="section"]'));
        self::assertCount(0, $crawler->filter('a[data-subtask-new-open]'));

        $this->client->request('GET', '/tasks/'.$logo.'/subtasks/new');
        self::assertResponseRedirects('/tasks/'.$logo);
        $this->client->request('POST', '/tasks/'.$logo.'/subtasks/new', ['_token' => $this->token($crawler), 'title' => 'Too deep']);
        self::assertResponseRedirects('/tasks/'.$logo);
        $this->client->followRedirect();
        self::assertSelectorTextContains('main', 'A subtask goes under a task of the same project that is not a subtask itself.');
        self::assertFalse($this->em->getConnection()->fetchOne('SELECT id FROM task WHERE title = ?', ['Too deep']));
    }

    public function testATaskOfAnArchivedProjectOffersNoNewSubtask(): void
    {
        $this->signIn();
        $project = $this->seed();
        $id = $this->taskId('Wireframes');
        $crawler = $this->client->request('GET', '/tasks/'.$id);
        $this->scoped(function () use ($project): void {
            ($this->em->find(Project::class, $project) ?? throw new \LogicException('Project.'))->archive(new \DateTimeImmutable());
            $this->em->flush();
        });

        self::assertCount(0, $this->client->request('GET', '/tasks/'.$id)->filter('a[data-subtask-new-open]'));
        $this->client->request('POST', '/tasks/'.$id.'/subtasks/new', ['_token' => $this->token($crawler), 'title' => 'Late']);
        self::assertResponseRedirects('/tasks/'.$id);
        $this->client->followRedirect();
        self::assertSelectorTextContains('main', 'The project is archived. Restore it first.');
        self::assertFalse($this->em->getConnection()->fetchOne('SELECT id FROM task WHERE title = ?', ['Late']));
    }

    public function testAnInactivePersonCannotTakeOrFollowTheTask(): void
    {
        $this->signIn();
        $this->seed();
        $id = $this->taskId('Brief');
        $jana = $this->membershipId('jana@example.com');
        $this->scoped(function () use ($jana): void {
            $membership = $this->em->find(Membership::class, $jana) ?? throw new \LogicException('Membership.');
            $membership->deactivate(new \DateTimeImmutable());
            $this->em->flush();
        });
        $crawler = $this->client->request('GET', '/tasks/'.$id);
        self::assertSame(['Nobody', 'Example Company'], $crawler->filter('#task-responsible option')->each(static fn (Crawler $option): string => trim($option->text())));
        $token = $this->token($crawler);

        $this->client->request('POST', '/tasks/'.$id.'/responsible', ['_token' => $token, 'responsible' => $jana]);
        self::assertResponseRedirects('/tasks/'.$id);
        $this->client->followRedirect();
        self::assertSelectorTextContains('main', 'Choose an active person of the organisation as responsible.');

        $this->client->request('POST', '/tasks/'.$id.'/watchers', ['_token' => $token, 'person' => $jana]);
        $this->client->followRedirect();
        self::assertSelectorTextContains('main', 'Choose an active person of the organisation to follow the task.');
        self::assertNull($this->em->getConnection()->fetchOne('SELECT responsible_id FROM task WHERE id = ?', [$id]));
        self::assertSame(0, $this->rows('SELECT COUNT(*) FROM task_watcher WHERE task_id = ?', [$id]));
    }

    public function testADateThatIsNoDateIsRefusedAndAStatusOfAnotherProjectIsNotFound(): void
    {
        $this->signIn();
        $this->seed();
        $id = $this->taskId('Brief');
        $crawler = $this->client->request('GET', '/tasks/'.$id);
        $token = $this->token($crawler);

        $this->client->request('POST', '/tasks/'.$id.'/due', ['_token' => $token, 'due' => '2026-02-30']);
        $this->client->followRedirect();
        self::assertSelectorTextContains('main', 'Enter the due date as a date.');

        $this->client->request('POST', '/tasks/'.$id.'/status', ['_token' => $token, 'status' => '01900000-0000-7000-8000-000000000000']);
        self::assertResponseStatusCodeSame(404);
    }

    public function testAPropertyChangedInARowComesBackToTheListWithItsFilters(): void
    {
        $this->signIn();
        $project = $this->seed();
        $id = $this->taskId('Brief');
        $list = $this->client->request('GET', '/projects/'.$project.'?status=all');
        $form = $list->filter('form[data-inline-edit="priority"][action="/tasks/'.$id.'/priority"]');
        self::assertSame('/projects/'.$project.'?status=all', $form->filter('input[name="return"]')->attr('value'));

        $this->client->request('POST', '/tasks/'.$id.'/priority', ['_token' => $form->filter('input[name="_token"]')->attr('value'), 'return' => '/projects/'.$project.'?status=all', 'priority' => 'urgent']);

        self::assertResponseRedirects('/projects/'.$project.'?status=all', 303);
        self::assertSame('urgent', $this->em->getConnection()->fetchOne('SELECT priority FROM task WHERE id = ?', [$id]));
    }

    public function testAChangeComesBackToTheBoardOrMyTasksAndNowhereElse(): void
    {
        $this->signIn();
        $project = $this->seed();
        $id = $this->taskId('Brief');
        $token = $this->token($this->client->request('GET', '/tasks/'.$id));

        foreach (['/projects/'.$project.'/board?due=overdue', '/projects/'.$project.'/board', '/my-tasks?tab=watching', '/my-tasks', '/tasks?view=overdue&sort=-priority', '/projects/'.$project] as $place) {
            $this->client->request('POST', '/tasks/'.$id.'/due', ['_token' => $token, 'return' => $place, 'due' => '2026-12-24']);
            self::assertResponseRedirects($place, 303, $place);
        }
        foreach (['https://example.com/my-tasks', '//example.com/my-tasks', '/projects/'.$project.'/settings', '/projects/'.$project.'/board/x', '/projects/nope', '/my-tasks#top', '/admin', "/my-tasks\n", 'my-tasks'] as $elsewhere) {
            $this->client->request('POST', '/tasks/'.$id.'/due', ['_token' => $token, 'return' => $elsewhere, 'due' => '2026-12-24']);
            self::assertResponseRedirects('/tasks/'.$id, 303, $elsewhere);
        }
        self::assertSame('2026-12-24', $this->em->getConnection()->fetchOne('SELECT due_on FROM task WHERE id = ?', [$id]));
    }

    public function testARefusalInARowIsToldOnTheListItCameFrom(): void
    {
        $this->signIn();
        $project = $this->seed();
        $id = $this->taskId('Brief');
        $token = $this->token($this->client->request('GET', '/tasks/'.$id));

        $this->client->request('POST', '/tasks/'.$id.'/due', ['_token' => $token, 'return' => '/projects/'.$project, 'due' => '2026-02-30']);

        self::assertResponseRedirects('/projects/'.$project, 303);
        $this->client->followRedirect();
        self::assertSelectorTextContains('main', 'Enter the due date as a date.');
    }

    public function testEveryChangeNeedsItsToken(): void
    {
        $this->signIn();
        $this->seed();
        $id = $this->taskId('Brief');

        foreach (['title', 'description', 'status', 'responsible', 'due', 'priority', ...(self::tagsInstalled() ? ['tags'] : []), 'section', 'watch', 'unwatch', 'watchers', 'subtasks/new', 'comments'] as $action) {
            $this->client->request('POST', '/tasks/'.$id.'/'.$action, ['_token' => 'wrong', 'body' => 'Hello']);
            self::assertResponseStatusCodeSame(403, $action);
        }
        $comment = $this->janaComments($id);
        foreach (['edit', 'delete'] as $action) {
            $this->client->request('POST', '/comments/'.$comment.'/'.$action, ['_token' => 'wrong', 'body' => 'Changed']);
            self::assertResponseStatusCodeSame(403, $action);
        }
        self::assertSame(1, $this->rows('SELECT COUNT(*) FROM task_comment WHERE deleted_at IS NULL AND body = ?', ['Jana was here.']));
    }

    public function testAGuestFindsNoTaskNotSharedWithThemAndNeverReachesTheTrash(): void
    {
        $this->signIn(Role::Guest);
        $id = '01900000-0000-7000-8000-000000000000';

        foreach (['', '/tags', '/mention-candidates', '/subtasks/new'] as $path) {
            $this->client->request('GET', '/tasks/'.$id.$path);
            self::assertResponseStatusCodeSame(404, 'GET '.$path);
        }
        foreach (['/delete', '/restore'] as $path) {
            $this->client->request('POST', '/tasks/'.$id.$path);
            self::assertResponseStatusCodeSame(403, 'POST '.$path);
        }
        // What a guest does on a task they see (tests/Work/Infrastructure/Controller/GuestWorkTest.php)
        // still needs its token.
        foreach (['/tasks/'.$id.'/title', '/tasks/'.$id.'/comments', '/comments/'.$id.'/edit', '/markdown/preview'] as $url) {
            $this->client->request('POST', $url, ['text' => 'Hello']);
            self::assertResponseStatusCodeSame(403, $url);
        }
    }

    public function testThePreviewRendersTheTextAsTheSanitisedMarkdownOfThePage(): void
    {
        $this->signIn();
        $this->seed();
        $id = $this->taskId('Brief');
        $jana = $this->membershipId('jana@example.com');
        $crawler = $this->client->request('GET', '/tasks/'.$id);
        $editor = $crawler->filter('[data-comment-composer] [data-controller="markdown-editor"]');
        self::assertSame('/markdown/preview', $editor->attr('data-markdown-editor-preview-url-value'));
        self::assertSame('/tasks/'.$id.'/mention-candidates', $editor->attr('data-markdown-editor-mentions-url-value'));
        $token = (string) $editor->attr('data-markdown-editor-token-value');

        $this->client->request('POST', '/markdown/preview', ['_token' => $token, 'text' => "**Bold** <script>alert(1)</script> [x](javascript:alert(1)) @[Jana Example](membership:{$jana})"]);
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'text/html; charset=UTF-8');
        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('<strong>Bold</strong>', $html);
        self::assertStringNotContainsString('<script', $html);
        self::assertStringNotContainsString('javascript:', $html);
        self::assertStringContainsString('Jana Example', $html);

        $this->client->request('POST', '/markdown/preview', ['_token' => $token, 'text' => str_repeat('a', 20_000)]);
        self::assertResponseIsSuccessful();
        $this->client->request('POST', '/markdown/preview', ['_token' => $token, 'text' => str_repeat('a', 20_001)]);
        self::assertResponseStatusCodeSame(422);
        $this->client->request('POST', '/markdown/preview', ['_token' => 'wrong', 'text' => 'Hello']);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('GET', '/markdown/preview');
        self::assertResponseStatusCodeSame(405);
    }

    public function testTheMentionListHoldsThePeopleWhoSeeTheTask(): void
    {
        $this->signIn();
        $this->seed();
        $id = $this->taskId('Brief');

        $this->client->request('GET', '/tasks/'.$id.'/mention-candidates');
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        $data = json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame(['results' => [
            ['id' => $this->membershipId('testing@example.com'), 'name' => 'Example Company', 'initials' => 'EC'],
            ['id' => $this->membershipId('jana@example.com'), 'name' => 'Jana Example', 'initials' => 'JE'],
        ]], $data);

        // A task one cannot see is one that does not exist.
        $this->client->request('GET', '/tasks/01900000-0000-7000-8000-000000000000/mention-candidates');
        self::assertResponseStatusCodeSame(404);
    }

    public function testTheDiscussionIsOneTimelineOldestFirstWithTheCommentBoxUnderIt(): void
    {
        $this->signIn();
        $this->seed();
        $id = $this->taskId('Brief');
        $this->janaComments($id);

        $crawler = $this->client->request('GET', '/tasks/'.$id);
        self::assertSelectorTextContains('#task-discussion-title', 'Discussion and history');
        self::assertSame(['All', 'Comments', 'History'], $crawler->filter('[data-discussion-filter] a')->each(static fn (Crawler $tab): string => trim($tab->text())));
        self::assertSame('page', $crawler->filter('[data-discussion-filter] a')->first()->attr('aria-current'));
        $this->client->submit($crawler->filter('form[data-comment-composer]')->form(['body' => 'Mine **now**.']));
        $crawler = $this->client->followRedirect();

        $items = $crawler->filter('[data-task-history] > li');
        self::assertCount(3, $items);
        self::assertNotNull($items->eq(0)->attr('data-discussion-step'));
        self::assertStringContainsString('Created the task', $items->eq(0)->text());
        self::assertSame('Jana Example', trim($items->eq(1)->filter('[data-comment-author]')->text()));
        self::assertSame('Example Company', trim($items->eq(2)->filter('[data-comment-author]')->text()));
        self::assertSame('now', $items->eq(2)->filter('[data-comment-body] strong')->text());
        // The comment box comes after the timeline.
        self::assertCount(1, $crawler->filter('[data-task-history] ~ form[data-comment-composer]'));
        self::assertNotNull($crawler->filter('#comment-body[data-comment-editor]')->getNode(0));

        $crawler = $this->client->request('GET', '/tasks/'.$id.'?activity=comments');
        self::assertSame('page', $crawler->filter('[data-discussion-filter] a')->eq(1)->attr('aria-current'));
        self::assertCount(2, $crawler->filter('[data-task-history] > li[data-comment]'));
        self::assertCount(0, $crawler->filter('[data-task-history] > li[data-discussion-step]'));

        $crawler = $this->client->request('GET', '/tasks/'.$id.'?activity=history');
        self::assertCount(0, $crawler->filter('[data-task-history] > li[data-comment]'));
        self::assertCount(1, $crawler->filter('[data-task-history] > li[data-discussion-step]'));

        // Anything else is everything.
        $crawler = $this->client->request('GET', '/tasks/'.$id.'?activity=nonsense');
        self::assertCount(3, $crawler->filter('[data-task-history] > li'));
    }

    public function testTheFilesOfTheTaskAreListedUnderTheDescriptionWithTheirSizesAndImagesAsThumbnails(): void
    {
        $this->signIn();
        $this->seed();
        $id = $this->taskId('Brief');
        /** @var array<string, string> $files */
        $files = $this->scoped(function () use ($id): array {
            $me = $this->em->getRepository(Membership::class)->findOneBy(['role' => Role::Owner]) ?? throw new \LogicException('Membership.');
            $files = [];
            foreach ([['photo.png', 'image/png', 1_258_291], ['brief.pdf', 'application/pdf', 2048], ['notes.txt', 'text/plain', 512]] as [$name, $type, $size]) {
                $file = Id::generate();
                $attachment = new Attachment($file, 'task', $id, $name, $type, $size, str_repeat('a', 64), 'key/'.$file, $me->user()->id(), new \DateTimeImmutable('2026-11-08 10:00'));
                $this->em->persist($attachment);
                $files[$name] = $file;
            }
            $this->em->flush();

            return $files;
        });

        $crawler = $this->client->request('GET', '/tasks/'.$id);

        self::assertResponseIsSuccessful();
        $section = $crawler->filter('[data-task-attachments]');
        self::assertSame('Attachments (3)', trim((string) preg_replace('/\s+/', ' ', $section->filter('h2')->text())));
        self::assertSame(['photo.png', 'brief.pdf', 'notes.txt'], $section->filter('[data-attachment-link]')->each(static fn (Crawler $link): string => $link->text()));
        self::assertSame(["1.2\u{a0}MB", "2\u{a0}kB", "512\u{a0}B"], $section->filter('[data-attachment-size]')->each(static fn (Crawler $size): string => $size->text('', false)));
        self::assertSame('Example Company', $section->filter('[data-attachment-uploader]')->first()->text());
        $thumbnail = $section->filter('[data-attachment="'.$files['photo.png'].'"] img[data-attachment-thumbnail]');
        self::assertSame('/attachments/'.$files['photo.png'], $thumbnail->attr('src'));
        self::assertStringContainsString('object-cover', (string) $thumbnail->attr('class'));
        self::assertStringContainsString('size-16', (string) $thumbnail->attr('class'));
        self::assertCount(1, $section->filter('img[data-attachment-thumbnail]'));
        self::assertSame('pdf', $section->filter('[data-attachment="'.$files['brief.pdf'].'"] [data-attachment-link]')->attr('data-attachment-preview'));
        self::assertNotNull($section->filter('[data-attachment="'.$files['notes.txt'].'"] [data-attachment-link]')->attr('download'));
        self::assertCount(3, $section->filter('form[data-attachment-delete]'));
        self::assertSame('/tasks/'.$id.'#task-attachments-title', $section->filter('form[data-attachment-delete] input[name="return"]')->attr('value'));

        // The form without JavaScript, and the editors that take pasted and dropped files.
        $upload = $section->filter('form[data-attachment-upload]');
        self::assertSame('multipart/form-data', $upload->attr('enctype'));
        self::assertSame($id, $upload->filter('input[name="owner_id"]')->attr('value'));
        self::assertSame('Drag files here or choose', trim($upload->filter('[data-attachments-target="hint"]')->text()));
        self::assertSame($id, $crawler->filter('[data-comment-composer] [data-markdown-editor]')->attr('data-markdown-editor-upload-owner-value'));
        self::assertCount(1, $crawler->filter('dialog#attachment-viewer'));
    }

    public function testANewCommentIsPublicUnlessTheInternalSwitchIsTurnedOn(): void
    {
        $this->signIn();
        $this->seed();
        $id = $this->taskId('Brief');

        $crawler = $this->client->request('GET', '/tasks/'.$id);
        // Posted without Turbo, so the browser keeps the fragment of the redirect to the new comment.
        self::assertSame('false', $crawler->filter('form[data-comment-composer]')->attr('data-turbo'));
        $switch = $crawler->filter('#comment-internal');
        self::assertSame('switch', $switch->attr('role'));
        self::assertNull($switch->attr('checked'));
        self::assertSame('comment-audience', $switch->attr('aria-describedby'));
        self::assertSame('Everyone with access to this task will see the comment.', trim($crawler->filter('[data-comment-form-target="publicLabel"]')->text()));
        self::assertNull($crawler->filter('[data-comment-form-target="publicLabel"]')->attr('hidden'));
        self::assertSame('Only people of your organisation will see the comment.', trim($crawler->filter('[data-comment-form-target="internalLabel"]')->text()));
        self::assertNotNull($crawler->filter('[data-comment-form-target="internalLabel"]')->attr('hidden'));

        $this->client->submit($crawler->filter('form[data-comment-composer]')->form(['body' => 'Public one']));
        $first = $this->fetchId('SELECT id FROM task_comment WHERE body = ?', ['Public one']);
        self::assertResponseRedirects('/tasks/'.$id.'#comment-'.$first);
        self::assertResponseStatusCodeSame(303);

        $crawler = $this->client->followRedirect();
        $form = $crawler->filter('form[data-comment-composer]')->form(['body' => 'Internal one']);
        $checkbox = $form['internal'];
        self::assertInstanceOf(\Symfony\Component\DomCrawler\Field\ChoiceFormField::class, $checkbox);
        $checkbox->tick();
        $this->client->submit($form);
        $crawler = $this->client->followRedirect();

        // SQLite answers 1 and 0, PostgreSQL true and false.
        self::assertSame(
            [['body' => 'Public one', 'internal' => false], ['body' => 'Internal one', 'internal' => true]],
            array_map(static fn (array $row): array => ['body' => $row['body'], 'internal' => (bool) $row['internal']], $this->em->getConnection()->fetchAllAssociative('SELECT body, internal FROM task_comment ORDER BY created_at, id')),
        );
        self::assertCount(0, $crawler->filter('#comment-'.$first.' [data-comment-internal]'));
        $second = $this->fetchId('SELECT id FROM task_comment WHERE body = ?', ['Internal one']);
        self::assertSame('Internal', trim($crawler->filter('#comment-'.$second.' [data-comment-internal]')->text()));
        // The switch starts off again for the next comment.
        self::assertNull($crawler->filter('#comment-internal')->attr('checked'));
    }

    public function testACommentItCannotHaveKeepsTheTextNextToTheError(): void
    {
        $this->signIn();
        $this->seed();
        $id = $this->taskId('Brief');

        $crawler = $this->client->request('GET', '/tasks/'.$id);
        $form = $crawler->filter('form[data-comment-composer]')->form(['body' => '   ']);
        $checkbox = $form['internal'];
        self::assertInstanceOf(\Symfony\Component\DomCrawler\Field\ChoiceFormField::class, $checkbox);
        $checkbox->tick();
        $crawler = $this->client->submit($form);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('Write something first.', trim($crawler->filter('#comment-body-error')->text()));
        self::assertNotNull($crawler->filter('#comment-internal')->attr('checked'));
        self::assertNull($crawler->filter('[data-comment-form-target="internalLabel"]')->attr('hidden'));

        $long = str_repeat('a', TaskComment::MAX_BODY_LENGTH + 1);
        $crawler = $this->client->submit($crawler->filter('form[data-comment-composer]')->form(['body' => $long]));
        self::assertResponseStatusCodeSame(422);
        self::assertSame('A comment can have at most 20,000 characters.', trim($crawler->filter('#comment-body-error')->text()));
        self::assertSame($long, $crawler->filter('#comment-body')->text(normalizeWhitespace: false));
        self::assertSame('true', $crawler->filter('#comment-body')->attr('aria-invalid'));
        self::assertSame(0, $this->rows('SELECT COUNT(*) FROM task_comment', []));
    }

    public function testIEditMyCommentInPlace(): void
    {
        $this->signIn();
        $this->seed();
        $id = $this->taskId('Brief');
        $crawler = $this->client->request('GET', '/tasks/'.$id);
        $this->client->submit($crawler->filter('form[data-comment-composer]')->form(['body' => 'First *draft*']));
        $comment = $this->fetchId('SELECT id FROM task_comment WHERE body = ?', ['First *draft*']);
        $crawler = $this->client->followRedirect();

        $edit = $crawler->filter('#comment-'.$comment.' [data-comment-edit]');
        self::assertSame('/tasks/'.$id.'?edit_comment='.$comment.'#comment-'.$comment, $edit->attr('href'));
        self::assertCount(0, $crawler->filter('#comment-'.$comment.' [data-comment-edited]'));

        $crawler = $this->client->request('GET', '/tasks/'.$id.'?edit_comment='.$comment);
        self::assertSame('First *draft*', $crawler->filter('#comment-edit-'.$comment)->text(normalizeWhitespace: false));
        self::assertCount(0, $crawler->filter('#comment-'.$comment.' [data-comment-menu]'));

        $crawler = $this->client->submit($crawler->filter('form[data-comment-edit-form]')->form(['body' => ' ']));
        self::assertResponseStatusCodeSame(422);
        self::assertSame('Write something first.', trim($crawler->filter('#comment-edit-'.$comment.'-error')->text()));
        self::assertSame(' ', $crawler->filter('#comment-edit-'.$comment)->text(normalizeWhitespace: false));

        $this->client->submit($crawler->filter('form[data-comment-edit-form]')->form(['body' => 'Final']));
        self::assertResponseRedirects('/tasks/'.$id.'#comment-'.$comment);
        $crawler = $this->client->followRedirect();
        self::assertSame('Final', trim($crawler->filter('#comment-'.$comment.' [data-comment-body]')->text()));
        $edited = $crawler->filter('#comment-'.$comment.' [data-comment-edited]');
        self::assertSame('edited', trim($edited->text()));
        self::assertStringStartsWith('Edited ', (string) $edited->attr('title'));
    }

    public function testICannotEditTheCommentOfAnotherButTheOwnerDeletesAndRestoresIt(): void
    {
        $this->signIn();
        $this->seed();
        $id = $this->taskId('Brief');
        $comment = $this->janaComments($id);

        $crawler = $this->client->request('GET', '/tasks/'.$id);
        self::assertCount(0, $crawler->filter('#comment-'.$comment.' [data-comment-edit]'));
        // Deleting asks nothing: the message undoes it.
        $delete = $crawler->filter('#comment-'.$comment.' form[data-comment-delete]');
        self::assertNull($delete->attr('data-confirm-title'));

        // Its form does not open, and a post is refused.
        $crawler = $this->client->request('GET', '/tasks/'.$id.'?edit_comment='.$comment);
        self::assertCount(0, $crawler->filter('form[data-comment-edit-form]'));
        $this->client->request('POST', '/comments/'.$comment.'/edit', ['_token' => $this->token($crawler), 'body' => 'Words in her mouth']);
        self::assertResponseRedirects('/tasks/'.$id.'#comment-'.$comment);
        $this->client->followRedirect();
        self::assertSelectorTextContains('main', 'Only the author can change this comment.');
        self::assertSame('Jana was here.', $this->em->getConnection()->fetchOne('SELECT body FROM task_comment WHERE id = ?', [$comment]));

        $this->client->submit($delete->form());
        self::assertResponseRedirects('/tasks/'.$id.'#comment-'.$comment);
        $crawler = $this->client->followRedirect();
        $item = $crawler->filter('#comment-'.$comment);
        self::assertSame('The comment is deleted · Restore', trim(preg_replace('/\s+/', ' ', $item->filter('[data-comment-deleted]')->text()) ?? ''));
        self::assertCount(0, $item->filter('[data-comment-body]'));
        self::assertCount(0, $item->filter('[data-comment-menu]'));
        // The text is kept for a restore, yet never sent while deleted.
        self::assertStringNotContainsString('Jana was here.', (string) $this->client->getResponse()->getContent());
        self::assertSame(['Jana was here.', 1], [
            $this->em->getConnection()->fetchOne('SELECT body FROM task_comment WHERE id = ?', [$comment]),
            $this->rows('SELECT COUNT(*) FROM task_comment WHERE id = ? AND deleted_by IS NOT NULL', [$comment]),
        ]);
        $flash = $crawler->filter('[data-task-trashed]');
        self::assertStringContainsString('The comment is deleted.', $flash->text());
        $undo = $flash->filter('form[data-alert-action]');
        self::assertSame('/comments/'.$comment.'/restore', $undo->attr('action'));
        self::assertSame('Undo', trim($undo->filter('button')->text()));

        $this->client->submit($undo->form());
        self::assertResponseRedirects('/tasks/'.$id.'#comment-'.$comment);
        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('main', 'The comment is restored.');
        self::assertSame('Jana was here.', trim($crawler->filter('#comment-'.$comment.' [data-comment-body]')->text()));

        // Restored from its place in the discussion as well.
        $this->client->submit($crawler->filter('#comment-'.$comment.' form[data-comment-delete]')->form());
        $crawler = $this->client->followRedirect();
        $this->client->submit($crawler->filter('#comment-'.$comment.' form[data-comment-restore]')->form());
        $crawler = $this->client->followRedirect();
        self::assertCount(1, $crawler->filter('#comment-'.$comment.' [data-comment-body]'));
    }

    private function signIn(Role $role = Role::Owner): void
    {
        $this->browser->seed(role: $role);
        $this->browser->signIn();
    }

    /**
     * Website, with Brief in no section; Wireframes (overdue, high, mine,
     * tagged Design) with its subtask Logo in Design; a section Build; the
     * tags Design and Urgent; Jana Example as a colleague.
     */
    private function seed(): string
    {
        $crawler = $this->client->request('GET', '/projects/new');
        $this->client->submit($crawler->filter('#project-form')->form(['name' => 'Website']));
        $id = $this->projectId('Website');
        $jana = new User('jana@example.com', 'not a hash', 'Jana Example');
        $this->em->persist($jana);
        $this->em->flush();
        $this->browser->fixtures->join($jana, Role::Member);
        $this->scoped(function () use ($id): void {
            $project = $this->em->find(Project::class, $id) ?? throw new \LogicException('Project.');
            [$open, $active] = $this->em->getRepository(ProjectStatus::class)->findBy(['project' => $project], ['position' => 'ASC']);
            $me = $this->em->getRepository(Membership::class)->findOneBy(['role' => Role::Owner]) ?? throw new \LogicException('Membership.');
            $design = new Section($project, 'Design', 0);
            $build = new Section($project, 'Build', 1);
            $now = new \DateTimeImmutable();
            $userId = $me->user()->id();
            $brief = new Task($project, 'Brief', $open, 0, $userId, $now);
            $wireframes = new Task($project, 'Wireframes', $active, 1, $userId, $now, $design);
            $wireframes->assign($me);
            $wireframes->dueOn(new \DateTimeImmutable('-3 days midnight'));
            $wireframes->prioritise(Priority::High);
            $wireframes->describe("Three options.\nAnd a fourth.");
            $logo = new Task($project, 'Logo', $open, 2, $userId, $now, $design, $wireframes);
            $entities = [$design, $build, $brief, $wireframes, $logo];
            if (self::tagsInstalled()) {
                $label = new Tag('Design', TagColour::Green, new \DateTimeImmutable(), null);
                $entities[] = $label;
                $entities[] = new Tag('Urgent', TagColour::Red, new \DateTimeImmutable(), null);
                $entities[] = new TagLink($label, 'task', $wireframes->id(), new \DateTimeImmutable(), null);
            }
            foreach ($entities as $entity) {
                $this->em->persist($entity);
            }
            $this->em->flush();
        });

        return $id;
    }

    /**
     * Jana Example's internal comment on the task, which reads "Jana was here.".
     */
    private function janaComments(string $taskId): string
    {
        return $this->scoped(function () use ($taskId): string {
            $task = $this->em->find(Task::class, $taskId) ?? throw new \LogicException('Task.');
            $jana = $this->em->find(Membership::class, $this->membershipId('jana@example.com')) ?? throw new \LogicException('Membership.');
            $comment = new TaskComment($task, $jana, 'Jana was here.', true, new \DateTimeImmutable());
            $this->em->persist($comment);
            $this->em->flush();

            return $comment->id();
        });
    }

    private function token(Crawler $crawler): string
    {
        return (string) $crawler->filter('[data-task-details] input[name="_token"]')->attr('value');
    }

    private function projectId(string $name): string
    {
        return $this->fetchId('SELECT id FROM project WHERE name = ?', [$name]);
    }

    private function sectionId(string $project, string $name): string
    {
        return $this->fetchId('SELECT id FROM project_section WHERE project_id = ? AND name = ?', [$project, $name]);
    }

    private function statusId(string $project, string $name): string
    {
        return $this->fetchId('SELECT id FROM project_status WHERE project_id = ? AND name = ?', [$project, $name]);
    }

    private function taskId(string $title): string
    {
        return $this->fetchId('SELECT id FROM task WHERE title = ?', [$title]);
    }

    private function membershipId(string $email): string
    {
        return $this->fetchId('SELECT m.id FROM membership m JOIN app_user u ON u.id = m.user_id WHERE u.email = ?', [$email]);
    }

    /**
     * @param list<string> $parameters
     */
    private function rows(string $sql, array $parameters): int
    {
        $count = $this->em->getConnection()->fetchOne($sql, $parameters);

        return is_numeric($count) ? (int) $count : throw new \LogicException('A count.');
    }

    /**
     * @param list<string> $parameters
     */
    private function fetchId(string $sql, array $parameters): string
    {
        $id = $this->em->getConnection()->fetchOne($sql, $parameters);
        self::assertIsString($id);

        return $id;
    }

    /**
     * @template T
     *
     * @param callable(): T $work
     *
     * @return T
     */
    private function scoped(callable $work): mixed
    {
        return $work();
    }
}
