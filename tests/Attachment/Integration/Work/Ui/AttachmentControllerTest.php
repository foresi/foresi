<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Attachment\Integration\Work\Ui;

use Doctrine\ORM\EntityManagerInterface;
use Foresi\Attachment\Application\AttachmentFiles;
use Foresi\Attachment\Application\AttachmentFileUnreadable;
use Foresi\Attachment\Application\PurgeAttachmentTrashDaily;
use Foresi\Attachment\Application\PurgeDeletedAttachments;
use Foresi\Attachment\Infrastructure\Controller\AttachmentController;
use Foresi\Identity\Domain\Membership;
use Foresi\Identity\Domain\Role;
use Foresi\Shared\Domain\Id;
use Foresi\Tests\Identity\Support\SignedInBrowser;
use Foresi\Work\Domain\Project;
use Foresi\Work\Domain\ProjectStatus;
use Foresi\Work\Domain\Task;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

/**
 * Uploading a file to a task and opening it again: only for whom may see the
 * task, and only ever as an image, a PDF, a video or bytes to download.
 */
final class AttachmentControllerTest extends WebTestCase
{
    private const string PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

    private KernelBrowser $client;
    private SignedInBrowser $browser;
    private EntityManagerInterface $em;
    private string $task;
    /** @var list<string> */
    private array $paths = [];

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->em = self::getContainer()->get('doctrine.orm.entity_manager');
        $this->browser = new SignedInBrowser($this->client, $this->em);
    }

    protected function tearDown(): void
    {
        foreach ($this->paths as $path) {
            @unlink($path);
        }
        parent::tearDown();
    }

    public function testAnImageUploadedToATaskIsShownInlineWithItsSniffedType(): void
    {
        $this->seed();

        $this->upload($this->file($this->png(), 'Příloha "1".png', 'text/html'));

        self::assertResponseStatusCodeSame(201);
        $body = $this->json();
        self::assertSame(['id', 'url', 'name', 'mediaType', 'size'], array_keys($body));
        $id = $this->uploaded('id');
        self::assertSame('/attachments/'.$id, $body['url']);
        self::assertSame(['Příloha "1".png', 'image/png', \strlen($this->png())], [$body['name'], $body['mediaType'], $body['size']]);
        self::assertSame(['owner_kind' => 'task', 'owner_id' => $this->task], $this->em->getConnection()->fetchAssociative('SELECT owner_kind, owner_id FROM attachment WHERE id = ?', [$id]));

        $this->client->request('GET', $this->uploaded('url'));

        self::assertResponseIsSuccessful();
        $headers = $this->client->getResponse()->headers;
        self::assertSame('image/png', $headers->get('Content-Type'));
        self::assertSame("inline; filename=\"P__loha _1_.png\"; filename*=utf-8''P%C5%99%C3%ADloha%20%221%22.png", $headers->get('Content-Disposition'));
        $this->assertGuarded();
        self::assertSame($this->png(), $this->client->getInternalResponse()->getContent());
    }

    public function testAnythingButImagesPdfsAndVideosIsDownloadedAsBytes(): void
    {
        $this->seed();

        foreach ([
            'page.html' => '<!doctype html><html><body><script>alert(1)</script></body></html>',
            'logo.svg' => '<?xml version="1.0"?><svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>',
            'notes.txt' => 'plain words',
        ] as $name => $bytes) {
            $this->upload($this->file($bytes, $name, 'image/png'));
            self::assertResponseStatusCodeSame(201, $name);
            $this->client->request('GET', $this->uploaded('url'));

            self::assertResponseIsSuccessful();
            $headers = $this->client->getResponse()->headers;
            self::assertSame('application/octet-stream', $headers->get('Content-Type'), $name);
            self::assertStringStartsWith('attachment; filename=', (string) $headers->get('Content-Disposition'), $name);
            $this->assertGuarded();
        }
    }

    public function testAPdfIsShownWithoutTheSandboxThatKeepsBrowsersFromRenderingIt(): void
    {
        $this->seed();
        $pdf = "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\ntrailer << /Root 1 0 R >>\n%%EOF\n";

        $this->upload($this->file($pdf, 'brief.pdf'));
        self::assertResponseStatusCodeSame(201);
        $this->client->request('GET', $this->uploaded('url'));

        self::assertResponseIsSuccessful();
        $headers = $this->client->getResponse()->headers;
        self::assertSame('application/pdf', $headers->get('Content-Type'));
        self::assertStringStartsWith('inline;', (string) $headers->get('Content-Disposition'));
        $this->assertGuarded(AttachmentController::PDF_POLICY);
        self::assertSame("default-src 'none'", $headers->get('Content-Security-Policy'));
    }

    public function testAPartOfAFileIsServedWithoutHashingItWhileTheWholeIsStillProved(): void
    {
        $this->seed();
        $this->upload($this->file('0123456789', 'clip.txt'));
        $id = $this->uploaded('id');
        $key = $this->em->getConnection()->fetchOne('SELECT storage_key FROM attachment WHERE id = ?', [$id]);
        self::assertIsString($key);
        $directory = self::getContainer()->getParameter('app.attachments_dir');

        $this->client->request('GET', '/attachments/'.$id, server: ['HTTP_RANGE' => 'bytes=2-5']);
        self::assertResponseStatusCodeSame(206);
        self::assertSame('2345', $this->client->getInternalResponse()->getContent());
        $this->assertGuarded();

        // Changed on the disk: a part is not proved, the whole still is.
        file_put_contents($directory.'/'.$key, 'abcdefghij');
        $this->client->request('GET', '/attachments/'.$id, server: ['HTTP_RANGE' => 'bytes=2-5']);
        self::assertResponseStatusCodeSame(206);
        self::assertSame('cdef', $this->client->getInternalResponse()->getContent());
        $this->client->request('GET', '/attachments/'.$id);
        self::assertResponseStatusCodeSame(404);
    }

    public function testTheUploaderOrAnOwnerDeletesAFileAndGoesBackToTheLocalPage(): void
    {
        $this->seed();
        $page = '/tasks/'.$this->task.'#task-attachments-title';
        $this->upload($this->file('report', 'report.txt'));
        $id = $this->uploaded('id');

        $this->client->request('POST', '/attachments/'.$id.'/delete', ['_token' => 'forged', 'return' => $page]);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', '/attachments/'.Id::generate().'/delete', ['_token' => $this->token(AttachmentController::DELETE_TOKEN), 'return' => $page]);
        self::assertResponseStatusCodeSame(404);
        self::assertNull($this->em->getConnection()->fetchOne('SELECT deleted_at FROM attachment WHERE id = ?', [$id]));

        $this->client->request('POST', '/attachments/'.$id.'/delete', ['_token' => $this->token(AttachmentController::DELETE_TOKEN), 'return' => $page]);
        self::assertResponseStatusCodeSame(303);
        self::assertResponseRedirects($page);
        self::assertNotNull($this->em->getConnection()->fetchOne('SELECT deleted_at FROM attachment WHERE id = ?', [$id]));
        $this->client->request('GET', '/attachments/'.$id);
        self::assertResponseStatusCodeSame(404);

        foreach (['https://evil.example.com/', '//evil.example.com/', '/\\evil.example.com', ''] as $elsewhere) {
            $this->upload($this->file('report', 'report.txt'));
            $this->client->request('POST', '/attachments/'.$this->uploaded('id').'/delete', ['_token' => $this->token(AttachmentController::DELETE_TOKEN), 'return' => $elsewhere]);
            self::assertResponseRedirects('/', 303, $elsewhere);
        }
    }

    public function testADeletedFileComesBackByTheUndoOfItsMessageOrFromTheDeletedFilesOfItsTask(): void
    {
        $this->seed();
        $page = '/tasks/'.$this->task.'#task-attachments-title';
        $this->upload($this->file('report', 'report.txt'));
        $id = $this->uploaded('id');

        // Deleting asks nothing: the form carries no confirmation.
        $crawler = $this->client->request('GET', '/tasks/'.$this->task);
        $delete = $crawler->filter('form[data-attachment-delete]');
        self::assertNull($delete->attr('data-confirm-title'));
        self::assertCount(0, $crawler->filter('[data-attachment-trash]'));

        $this->client->submit($delete->form());
        self::assertResponseRedirects($page, 303);
        self::assertNotNull($this->em->getConnection()->fetchOne('SELECT deleted_by FROM attachment WHERE id = ?', [$id]));
        $crawler = $this->client->followRedirect();
        $flash = $crawler->filter('[data-attachment-trashed]');
        self::assertStringContainsString('The file report.txt is deleted.', $flash->text());
        $undo = $flash->filter('form[data-alert-action]');
        self::assertSame('Undo', trim($undo->filter('button')->text()));

        // The deleted file is listed under the files, never served.
        self::assertCount(0, $crawler->filter('[data-attachment="'.$id.'"]'));
        $trash = $crawler->filter('[data-attachment-trash]');
        self::assertStringContainsString('Deleted files (1)', $trash->filter('summary')->text());
        self::assertStringContainsString('report.txt', $trash->text());
        self::assertCount(0, $trash->filter('a[href="/attachments/'.$id.'"]'));
        $this->client->request('GET', '/attachments/'.$id);
        self::assertResponseStatusCodeSame(404);

        $this->client->submit($undo->form());
        self::assertResponseRedirects($page, 303);
        $crawler = $this->client->followRedirect();
        self::assertStringContainsString('The file report.txt is restored.', $crawler->filter('main')->text());
        self::assertCount(1, $crawler->filter('[data-attachment="'.$id.'"]'));
        self::assertCount(0, $crawler->filter('[data-attachment-trash]'));
        $this->client->request('GET', '/attachments/'.$id);
        self::assertResponseIsSuccessful();

        // Restore from the deleted files of the task.
        $crawler = $this->client->request('GET', '/tasks/'.$this->task);
        $this->client->submit($crawler->filter('form[data-attachment-delete]')->form());
        $crawler = $this->client->followRedirect();
        $restore = $crawler->filter('[data-attachment-deleted="'.$id.'"] form[data-attachment-restore]');
        self::assertSame(['Restore', 'Restore report.txt'], [trim($restore->filter('button')->text()), $restore->filter('button')->attr('aria-label')]);
        $this->client->submit($restore->form());
        self::assertResponseRedirects($page, 303);
        self::assertNull($this->em->getConnection()->fetchOne('SELECT deleted_at FROM attachment WHERE id = ?', [$id]));

        $this->client->request('POST', '/attachments/'.$id.'/restore', ['_token' => 'forged', 'return' => $page]);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', '/attachments/'.Id::generate().'/restore', ['_token' => $this->token(AttachmentController::DELETE_TOKEN), 'return' => $page]);
        self::assertResponseStatusCodeSame(404);
    }

    public function testAMemberNeitherSeesNorRestoresTheDeletedFileOfAnother(): void
    {
        $this->seed();
        $page = '/tasks/'.$this->task;
        $this->upload($this->file('report', 'report.txt'));
        $id = $this->uploaded('id');
        $connection = $this->em->getConnection();
        $connection->update('attachment', ['uploaded_by' => Id::generate(), 'deleted_at' => '2026-11-18 10:00:00'], ['id' => $id]);
        $connection->executeStatement('UPDATE membership SET role = ?', [Role::Member->value]);

        $crawler = $this->client->request('GET', $page);
        self::assertCount(0, $crawler->filter('[data-attachment-trash]'));
        $this->client->request('POST', '/attachments/'.$id.'/restore', ['_token' => $this->token(AttachmentController::DELETE_TOKEN), 'return' => $page]);
        self::assertResponseRedirects($page, 303);
        $this->client->followRedirect();
        self::assertSelectorTextContains('main', 'You cannot restore this file');
        self::assertNotNull($connection->fetchOne('SELECT deleted_at FROM attachment WHERE id = ?', [$id]));
    }

    public function testFilesDeletedMoreThan30DaysAgoArePurgedWithTheirFileOnDisk(): void
    {
        $this->seed();
        $connection = $this->em->getConnection();
        $files = self::getContainer()->get(AttachmentFiles::class);
        $ids = [];
        foreach (['old', 'recent', 'standing'] as $name) {
            $this->upload($this->file($name, $name.'.txt'));
            $ids[$name] = $this->uploaded('id');
        }
        $now = new \DateTimeImmutable('2026-11-19 03:00:00');
        $connection->update('attachment', ['deleted_at' => '2026-10-19 02:59:59', 'deleted_by' => Id::generate()], ['id' => $ids['old']]);
        $connection->update('attachment', ['deleted_at' => '2026-10-20 10:00:00', 'deleted_by' => Id::generate()], ['id' => $ids['recent']]);
        $key = $connection->fetchOne('SELECT storage_key FROM attachment WHERE id = ?', [$ids['old']]);
        self::assertIsString($key);
        $files->locate($ids['old'], $key);

        $job = new PurgeAttachmentTrashDaily(self::getContainer()->get(PurgeDeletedAttachments::class), new MockClock($now));
        self::assertSame('attachment-trash-purge', $job->name());
        $job->run(null);

        self::assertEqualsCanonicalizing([$ids['recent'], $ids['standing']], $connection->fetchFirstColumn('SELECT id FROM attachment'));
        try {
            $files->locate($ids['old'], $key);
            self::fail('The file of a purged attachment is still on disk.');
        } catch (AttachmentFileUnreadable) {
        }
        self::assertSame(0, self::getContainer()->get(PurgeDeletedAttachments::class)->run($now));
    }

    public function testAMemberCannotDeleteTheFileOfAnother(): void
    {
        $this->seed();
        $page = '/tasks/'.$this->task;
        $this->upload($this->file('report', 'report.txt'));
        $id = $this->uploaded('id');
        $connection = $this->em->getConnection();
        $connection->update('attachment', ['uploaded_by' => Id::generate()], ['id' => $id]);
        $connection->executeStatement('UPDATE membership SET role = ?', [Role::Member->value]);

        $this->client->request('POST', '/attachments/'.$id.'/delete', ['_token' => $this->token(AttachmentController::DELETE_TOKEN), 'return' => $page]);

        self::assertResponseRedirects($page, 303);
        $this->client->followRedirect();
        self::assertSelectorTextContains('main', 'You cannot delete this file');
        self::assertNull($connection->fetchOne('SELECT deleted_at FROM attachment WHERE id = ?', [$id]));
    }

    public function testARefusedFileIsToldInTheEditorsJson(): void
    {
        $this->seed();

        $this->upload($this->file('', 'empty.txt'));
        self::assertResponseStatusCodeSame(422);
        self::assertSame(['error' => 'The selected file is empty'], $this->json());

        $this->upload(new UploadedFile($this->file('x', 'big.mov')->getPathname(), 'big.mov', null, \UPLOAD_ERR_INI_SIZE, true));
        self::assertResponseStatusCodeSame(422);
        self::assertSame(['error' => 'The selected file must be smaller than 50 MB'], $this->json());

        $this->upload(new UploadedFile($this->file('x', 'part.txt')->getPathname(), 'part.txt', null, \UPLOAD_ERR_PARTIAL, true));
        self::assertResponseStatusCodeSame(422);
        self::assertSame(['error' => 'The selected file could not be uploaded – try again'], $this->json());
        self::assertSame(0, $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM attachment'));
    }

    public function testAPlainFormGoesBackToItsPageWithTheError(): void
    {
        $this->seed();
        $page = '/tasks/'.$this->task;

        $this->upload($this->file('report', 'report.txt'), ['return' => $page]);
        self::assertResponseStatusCodeSame(303);
        self::assertResponseRedirects($page);
        self::assertSame(1, $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM attachment'));

        $this->upload($this->file('', 'empty.txt'), ['return' => $page]);
        self::assertResponseStatusCodeSame(303);
        self::assertResponseRedirects($page);
        $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'The selected file is empty');

        foreach (['https://evil.example.com/', '//evil.example.com/', '/\\evil.example.com', 'javascript:alert(1)'] as $elsewhere) {
            $this->upload($this->file('report', 'report.txt'), ['return' => $elsewhere]);
            self::assertResponseStatusCodeSame(303, $elsewhere);
            self::assertResponseRedirects('/', null, $elsewhere);
        }
    }

    public function testAnUploadWithoutAValidTokenOrToARecordNotSeenIsRefused(): void
    {
        $this->seed();

        $this->upload($this->file('x', 'a.txt'), ['_token' => 'forged']);
        self::assertResponseStatusCodeSame(403);

        $this->upload($this->file('x', 'a.txt'), ['owner_id' => Id::generate()]);
        self::assertResponseStatusCodeSame(404);

        $this->upload($this->file('x', 'a.txt'), ['owner_kind' => 'invoice']);
        self::assertResponseStatusCodeSame(404);
        self::assertSame(0, $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM attachment'));
    }

    public function testAnAttachmentThatIsUnknownDeletedOrOfARecordNotSeenIsNotFound(): void
    {
        $this->seed();
        $this->upload($this->file('report', 'report.txt'));
        $id = $this->uploaded('id');
        $row = $this->em->getConnection()->fetchAssociative('SELECT * FROM attachment WHERE id = ?', [$id]);
        self::assertIsArray($row);

        $this->client->request('GET', '/attachments/'.Id::generate());
        self::assertResponseStatusCodeSame(404);

        $unclaimed = $this->copy($row, ['owner_kind' => 'invoice']);
        $orphan = $this->copy($row, ['owner_id' => Id::generate()]);
        foreach ([$unclaimed, $orphan] as $hidden) {
            $this->client->request('GET', '/attachments/'.$hidden);
            self::assertResponseStatusCodeSame(404, $hidden);
        }

        $this->client->request('GET', '/attachments/'.$id);
        self::assertResponseIsSuccessful();
        $this->em->getConnection()->update('attachment', ['deleted_at' => '2026-11-08 10:00:00'], ['id' => $id]);
        $this->client->request('GET', '/attachments/'.$id);
        self::assertResponseStatusCodeSame(404);
    }

    public function testAGuestFindsNoFileOfARecordNotSharedWithThem(): void
    {
        $this->browser->seed(role: Role::Guest);
        $this->browser->signIn();

        $this->client->request('GET', '/attachments/'.Id::generate());
        self::assertResponseStatusCodeSame(404);
        $this->client->request('POST', '/attachments');
        self::assertResponseStatusCodeSame(403);
    }

    private function assertGuarded(string $policy = "sandbox; default-src 'none'"): void
    {
        $headers = $this->client->getResponse()->headers;
        self::assertSame('nosniff', $headers->get('X-Content-Type-Options'));
        self::assertSame($policy, $headers->get('Content-Security-Policy'));
        self::assertTrue($headers->hasCacheControlDirective('private'));
        self::assertTrue($headers->hasCacheControlDirective('no-cache'));
        self::assertFalse($headers->hasCacheControlDirective('public'));
    }

    /**
     * @param array<string, string> $fields
     */
    private function upload(UploadedFile $file, array $fields = []): void
    {
        $this->client->request('POST', '/attachments', $fields + [
            'owner_kind' => 'task',
            'owner_id' => $this->task,
            '_token' => $this->token(),
        ], ['file' => $file], ['HTTP_ACCEPT' => isset($fields['return']) ? 'text/html' : 'application/json']);
    }

    /**
     * A token of the signed-in session, as the task page will render it.
     */
    private function token(string $id = AttachmentController::TOKEN): string
    {
        $session = $this->client->getRequest()->getSession();
        $request = new Request();
        $request->setSession($session);
        $stack = self::getContainer()->get('request_stack');
        $stack->push($request);
        try {
            $token = self::getContainer()->get(CsrfTokenManagerInterface::class)->getToken($id)->getValue();
        } finally {
            $stack->pop();
        }
        $session->save();

        return $token;
    }

    private function file(string $bytes, string $name, ?string $clientType = null): UploadedFile
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'upload');
        file_put_contents($path, $bytes);
        $this->paths[] = $path;

        return new UploadedFile($path, $name, $clientType, null, true);
    }

    /**
     * @return array<mixed>
     */
    private function json(): array
    {
        $body = json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($body);

        return $body;
    }

    private function uploaded(string $field): string
    {
        $value = $this->json()[$field] ?? null;
        self::assertIsString($value);

        return $value;
    }

    private function png(): string
    {
        return base64_decode(self::PNG, true);
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, mixed> $changes
     */
    private function copy(array $row, array $changes): string
    {
        $id = Id::generate();
        $this->em->getConnection()->insert('attachment', ['id' => $id] + $changes + $row);

        return $id;
    }

    private function seed(): void
    {
        $this->browser->seed();
        $this->browser->signIn();
        $crawler = $this->client->request('GET', '/projects/new');
        $this->client->submit($crawler->filter('#project-form')->form(['name' => 'Website']));
        $projectId = $this->em->getConnection()->fetchOne('SELECT id FROM project WHERE name = ?', ['Website']);
        self::assertIsString($projectId);
        $project = $this->em->find(Project::class, $projectId) ?? throw new \LogicException('Project.');
        $status = $this->em->getRepository(ProjectStatus::class)->findOneBy(['project' => $project], ['position' => 'ASC']) ?? throw new \LogicException('Status.');
        $me = $this->em->getRepository(Membership::class)->findOneBy(['role' => Role::Owner]) ?? throw new \LogicException('Membership.');
        $task = new Task($project, 'Wireframes', $status, 0, $me->user()->id(), new \DateTimeImmutable());
        $this->em->persist($task);
        $this->em->flush();
        $this->task = $task->id();
    }
}
