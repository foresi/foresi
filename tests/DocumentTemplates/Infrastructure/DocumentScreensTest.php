<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\DocumentTemplates\Infrastructure;

use Doctrine\ORM\EntityManagerInterface;
use Foresi\DocumentTemplates\Application\LinkTargets;
use Foresi\DocumentTemplates\Application\View\DocumentLists;
use Foresi\DocumentTemplates\Application\View\RecordDocumentLists;
use Foresi\DocumentTemplates\Contract\RecordDocuments;
use Foresi\DocumentTemplates\Domain\Document;
use Foresi\DocumentTemplates\Domain\DocumentLink;
use Foresi\DocumentTemplates\Domain\DocumentStatus;
use Foresi\DocumentTemplates\Domain\DocumentTemplate;
use Foresi\DocumentTemplates\Domain\DocumentType;
use Foresi\DocumentTemplates\Domain\PageSettings;
use Foresi\DocumentTemplates\Domain\SignatureLevel;
use Foresi\DocumentTemplates\Domain\TemplateVersion;
use Foresi\Identity\Domain\Role;
use Foresi\Identity\Domain\User;
use Foresi\Shared\Application\View\Condition;
use Foresi\Shared\Application\View\ViewFilter;
use Foresi\Shared\Application\View\WorkingFilter;
use Foresi\Shared\Domain\Id;
use Foresi\Tests\DocumentTemplates\Support\FakeLinkTarget;
use Foresi\Tests\Identity\Support\SignedInBrowser;
use Foresi\Tests\Ui\Support\ListPageAssertions;
use Foresi\Ui\Contract\Dialog\DialogRequest;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * The screens of Documents under Sales: the list with its filters, the new
 * document in its dialog, the detail with its header actions per state, the
 * signers by order, the signed copy, and the fragment another module shows
 * on a record. Only staff see them.
 */
final class DocumentScreensTest extends WebTestCase
{
    use ListPageAssertions;
    private KernelBrowser $client;
    private SignedInBrowser $browser;
    private User $user;
    /** @var list<string> */
    private array $paths = [];

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->browser = new SignedInBrowser($this->client, self::getContainer()->get('doctrine.orm.entity_manager'));
    }

    protected function tearDown(): void
    {
        foreach ($this->paths as $path) {
            @unlink($path);
        }
        parent::tearDown();
    }

    public function testTheOwnerFindsDocumentsUnderSalesAndFiltersThem(): void
    {
        $this->signedIn();
        [$nda, $template] = $this->ndaWithTemplate('<h1>Mutual NDA</h1>');
        $contract = $this->type('Service contract', 'service_contract');
        $this->document($nda, $template, 'NDA with Example Ltd');
        $this->document($contract, $this->template($contract, 'Contract', '<p>Contract</p>'), 'Contract with Example Ltd');

        $crawler = $this->client->request('GET', '/documents');

        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('#sidebar [data-nav-sections] a[href="/documents"]'));
        self::assertCount(1, $crawler->filter('header a[data-document-new][data-dialog][href="/documents/new"]'));
        self::assertCount(2, $crawler->filter('[data-documents] tbody tr'));
        self::assertSelectorTextContains('[data-documents]', 'NDA with Example Ltd');
        self::assertSelectorTextContains('[data-documents]', 'Draft');

        // The addresses of the quick filters the list had before its views still narrow it.
        $this->client->request('GET', '/documents?type='.$contract->id().'&q=contract');
        self::assertResponseStatusCodeSame(303);
        $crawler = $this->client->followRedirect();
        self::assertStringEndsWith('q=contract', explode('&f=', $this->client->getRequest()->getUri())[0]);
        self::assertCount(1, $crawler->filter('[data-documents] tbody tr'));
        self::assertSelectorTextContains('[data-documents]', 'Contract with Example Ltd');

        $this->client->request('GET', '/documents?status=completed');
        $crawler = $this->client->followRedirect();
        self::assertCount(0, $crawler->filter('[data-documents] tbody tr'));
        self::assertStringContainsString('Nothing matches the filter', $crawler->filter('[data-documents]')->text());
        $this->client->request('GET', '/documents?status=draft&type='.$nda->id());
        self::assertSame(['NDA with Example Ltd'], $this->titles($this->client->followRedirect()));
        $this->client->request('GET', '/documents?status=trashed&type='.$nda->id());
        self::assertSame([], $this->titles($this->client->followRedirect()));
        // An address that names nothing is the list as it is.
        $this->client->request('GET', '/documents?status=unknown&type=unknown');
        $crawler = $this->client->followRedirect();
        self::assertCount(2, $crawler->filter('[data-documents] tbody tr'));
        self::assertStringEndsWith('/documents', $this->client->getRequest()->getUri());
    }

    public function testTheDocumentsAreAListWithViews(): void
    {
        $lists = self::getContainer()->get(DocumentLists::class);
        self::assertListWithViews($lists, 'document_templates.documents', ['title', 'type', 'status', 'created', 'trashed'], ['all' => false, 'trash' => false]);
        self::assertSame(['type', 'status'], $lists->list()->pinned);
        $this->signedIn();
        self::assertStringContainsString('No document types yet', $this->client->request('GET', '/documents')->text());
        [$nda, $template] = $this->ndaWithTemplate('<h1>Mutual NDA</h1>');
        $contract = $this->type('Service contract', 'service_contract');
        $contact = Id::generate();
        $first = new Document($contract, $this->template($contract, 'Contract', '<p>Contract</p>'), 'Contract with Example Ltd', $this->user->id(), new \DateTimeImmutable('2026-01-15 10:00'));
        $this->em()->persist($first);
        $this->document($nda, $template, 'NDA with 100% Example', $contact);
        $trashed = $this->document($nda, $template, 'NDA put away');
        $trashed->cancel(new \DateTimeImmutable());
        $trashed->trash($this->user->id(), new \DateTimeImmutable());
        $this->em()->flush();
        $choices = function (string $query): mixed {
            $this->client->request('GET', '/documents/type-choices'.$query);
            self::assertResponseIsSuccessful();

            return json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        };
        self::assertEqualsCanonicalizing(['results' => [['id' => $nda->id(), 'label' => 'NDA'], ['id' => $contract->id(), 'label' => 'Service contract']]], $choices(''));
        self::assertSame(['results' => [['id' => $contract->id(), 'label' => 'Service contract']]], $choices('?q=+SERVICE+'));
        // The chip of the filter names the type it holds.
        self::assertStringContainsString('Service contract', $this->client->request('GET', '/documents?f='.WorkingFilter::encode(ViewFilter::all(new Condition('type', 'is', $contract->id()))))->filter('[data-filter-bar]')->text());

        $kept = fn (Condition ...$conditions): array => $this->titles($this->client->request('GET', '/documents?f='.WorkingFilter::encode(ViewFilter::all(...$conditions))));
        $crawler = $this->client->request('GET', '/documents');
        self::assertListTable($crawler, '[data-documents]', ['widths' => '']);
        self::assertSame(['NDA with 100% Example', 'Contract with Example Ltd'], $this->titles($crawler));
        self::assertSame(['Title', 'Type', 'Status', 'Belongs to', 'Created'], $crawler->filter('[data-documents] thead th')->each(static fn (Crawler $head): string => $head->text()));
        self::assertSame('/documents/'.$first->id(), $crawler->filter('[data-documents] tbody tr')->eq(1)->filter('[data-row-link]')->attr('href'));
        self::assertStringContainsString('Not linked', $crawler->filter('[data-documents] tbody tr')->eq(1)->text());
        self::assertCount(0, $crawler->filter('[data-documents-more]'));

        self::assertSame(['NDA put away'], $this->titles($this->client->request('GET', '/documents?view=trash')));
        self::assertSame(['Contract with Example Ltd'], $kept(new Condition('type', 'is', $contract->id())));
        self::assertSame(['NDA with 100% Example', 'Contract with Example Ltd'], $kept(new Condition('status', 'is', 'draft')));
        self::assertSame(['NDA put away'], $kept(new Condition('trashed', 'is', true), new Condition('type', 'is', $nda->id())));
        self::assertSame(['Contract with Example Ltd'], $kept(new Condition('created', 'before', '2026-01-16')));
        self::assertSame(['NDA with 100% Example'], $this->titles(self::applyBuilder($this->client, '/documents', 'title', '100%')));
        // The search reads a wildcard as it is.
        self::assertSame(['NDA with 100% Example'], $this->titles($this->client->request('GET', '/documents?q=100%25')));
        self::assertSame([], $this->titles($this->client->request('GET', '/documents?q=0_W')));
        self::assertSame(['Contract with Example Ltd'], $this->titles($this->client->request('GET', '/documents?q=CONTRACT')));
    }

    public function testTheListShowsTheNewest200Documents(): void
    {
        $this->signedIn();
        [$nda, $template] = $this->ndaWithTemplate('<h1>Mutual NDA</h1>');
        for ($number = 1; $number <= 200; ++$number) {
            $this->em()->persist(new Document($nda, $template, 'NDA '.$number, $this->user->id(), new \DateTimeImmutable()));
        }
        $this->em()->flush();
        $crawler = $this->client->request('GET', '/documents');
        self::assertCount(200, $this->titles($crawler));
        self::assertCount(0, $crawler->filter('[data-documents-more]'));

        $this->document($nda, $template, 'NDA 201');
        $crawler = $this->client->request('GET', '/documents');
        self::assertCount(200, $this->titles($crawler));
        self::assertCount(1, $crawler->filter('[data-documents-more]'));
    }

    public function testAGuestMayNotSeeDocuments(): void
    {
        $this->browser->seed(role: Role::Guest);
        $this->browser->signIn();

        $this->client->request('GET', '/documents');
        self::assertResponseStatusCodeSame(403);
        $this->client->request('GET', '/documents/for/contact/'.Id::generate());
        self::assertResponseStatusCodeSame(403);
        $this->client->request('GET', '/settings/documents');
        self::assertResponseStatusCodeSame(403);
        $this->client->request('GET', '/documents/type-choices');
        self::assertResponseStatusCodeSame(403);
    }

    public function testTheNewDocumentDialogCreatesADraftWithTheLinkFromTheAddress(): void
    {
        $this->signedIn();
        [$nda, $template] = $this->ndaWithTemplate('<h1>Mutual NDA</h1>');
        $contactId = Id::generate();

        $crawler = $this->client->request('GET', '/documents/new?link_kind=contact&link_id='.$contactId, server: [$this->dialogHeader() => '1']);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('dialog#dialog-page #document-form'));
        self::assertSame($contactId, $crawler->filter('#document-form input[name="link_id"]')->attr('value'));
        self::assertSame('contact', $crawler->filter('#document-form input[name="link_kind"]')->attr('value'));
        // No module offers contacts here: the link shows as unavailable, and creating it is refused at the link.
        self::assertCount(1, $crawler->filter('#document-form [data-document-link-unavailable]'));
        $values = $crawler->filter('#document-form')->form()->getPhpValues();

        $crawler = $this->client->request('POST', '/documents/new', ['typeId' => $nda->id(), 'templateId' => $template->id(), 'title' => 'NDA with Example Ltd'] + $values, server: [$this->dialogHeader() => '1']);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('contact', $crawler->filter('#document-form')->text());

        // Without the link it is created and the dialog follows to the new document.
        $crawler = $this->client->request('GET', '/documents/new?type='.$nda->id(), server: [$this->dialogHeader() => '1']);
        $values = $crawler->filter('#document-form')->form()->getPhpValues();
        self::assertSame($nda->id(), $values['typeId']);
        // The templates are grouped under their type, the first of the type chosen picked.
        self::assertSame('NDA', $crawler->filter('#templateId optgroup')->attr('label'));
        self::assertSame($template->id(), $values['templateId']);
        $crawler = $this->client->request('POST', '/documents/new', ['templateId' => $template->id(), 'title' => ''] + $values, server: [$this->dialogHeader() => '1']);
        self::assertResponseStatusCodeSame(422);
        self::assertCount(1, $crawler->filter('#document-form [aria-invalid="true"]#title'));

        $this->client->request('POST', '/documents/new', ['templateId' => $template->id(), 'title' => 'NDA with Example Ltd'] + $values, server: [$this->dialogHeader() => '1']);
        $location = $this->location();
        self::assertMatchesRegularExpression('~^/documents/[0-9a-f-]{36}$~', $location);
        $document = $this->em()->getRepository(Document::class)->findOneBy(['title' => 'NDA with Example Ltd']);
        self::assertInstanceOf(Document::class, $document);
        self::assertSame(DocumentStatus::Draft, $document->status());
        self::assertSame('/documents/'.$document->id(), $location);
    }

    public function testADraftShowsItsTemplateAndGeneratesItsPdf(): void
    {
        $this->signedIn();
        [$nda, $template] = $this->ndaWithTemplate('<h1>Mutual NDA</h1><p>Between the parties.</p>');
        $document = $this->document($nda, $template, 'NDA with Example Ltd');

        $crawler = $this->client->request('GET', '/documents/'.$document->id());
        self::assertResponseIsSuccessful();
        self::assertSame('Draft', trim($crawler->filter('[data-document-status]')->text()));
        self::assertCount(1, $crawler->filter('header form[data-document-generate]'));
        self::assertCount(0, $crawler->filter('header form[data-document-send]'));
        self::assertStringContainsString('Mutual NDA', (string) $crawler->filter('iframe[data-document-preview="template"]')->attr('srcdoc'));

        $this->post('/documents/'.$document->id().'/generate', $crawler);
        self::assertResponseRedirects('/documents/'.$document->id());
        $crawler = $this->client->followRedirect();
        self::assertSame('Ready', trim($crawler->filter('[data-document-status]')->text()));
        $pdf = $crawler->filter('iframe[data-document-preview="pdf"]');
        self::assertCount(1, $pdf);
        self::assertMatchesRegularExpression('~^/attachments/[0-9a-f-]{36}$~', (string) $pdf->attr('src'));
        self::assertCount(1, $crawler->filter('header form[data-document-send]'));
        self::assertCount(0, $crawler->filter('header form[data-document-generate]'));

        $this->client->request('GET', (string) $pdf->attr('src'));
        self::assertResponseIsSuccessful();
        self::assertSame('application/pdf', $this->client->getResponse()->headers->get('Content-Type'));
    }

    public function testGenerateNamesTheVariablesTheTemplateMisses(): void
    {
        $this->signedIn();
        [$nda, $template] = $this->ndaWithTemplate('<p>{{ client.name }} and {{ deal.title }}</p>');
        $document = $this->document($nda, $template, 'NDA with Example Ltd');

        $crawler = $this->client->request('GET', '/documents/'.$document->id());
        self::assertSelectorTextContains('[data-document-preview-refused]', 'client.name');
        $this->post('/documents/'.$document->id().'/generate', $crawler);
        $crawler = $this->client->followRedirect();

        $error = $crawler->filter('[data-document-flash="error"]')->text();
        self::assertStringContainsString('client.name', $error);
        self::assertStringContainsString('deal.title', $error);
        self::assertSame('Draft', trim($crawler->filter('[data-document-status]')->text()));
    }

    public function testSignersByOrderTheSignedCopyAndBothSignaturesCompleteTheDocument(): void
    {
        $this->signedIn();
        [$nda, $template] = $this->ndaWithTemplate('<h1>Mutual NDA</h1>');
        $document = $this->document($nda, $template, 'NDA with Example Ltd');
        $crawler = $this->client->request('GET', '/documents/'.$document->id());
        $this->post('/documents/'.$document->id().'/generate', $crawler);

        // Two signers in the add dialog, one per order.
        $values = $this->dialogForm('/documents/'.$document->id().'/signers/new', '#signer-form');
        $this->dialogPost('/documents/'.$document->id().'/signers/new', ['name' => 'Jana Example', 'email' => 'jana@example.com', 'side' => 'theirs', 'order' => '1'] + $values);
        self::assertSame('/documents/'.$document->id(), $this->location());
        $this->dialogPost('/documents/'.$document->id().'/signers/new', ['name' => 'Petr Example', 'email' => 'not an address', 'side' => 'ours', 'order' => '2'] + $values);
        self::assertResponseStatusCodeSame(422);
        $this->dialogPost('/documents/'.$document->id().'/signers/new', ['name' => 'Petr Example', 'email' => 'petr@example.com', 'side' => 'ours', 'order' => '2'] + $values);

        $crawler = $this->client->request('GET', '/documents/'.$document->id());
        self::assertSame(['Jana Example'], $crawler->filter('[data-signer-order="1"] [data-signer-name]')->each(static fn (Crawler $n): string => trim($n->text())));
        self::assertSame(['Petr Example'], $crawler->filter('[data-signer-order="2"] [data-signer-name]')->each(static fn (Crawler $n): string => trim($n->text())));
        self::assertCount(2, $crawler->filter('header form[data-signer-mark-signed]'));

        // The signed copy in its dialog: a file that is not a PDF is refused at the field.
        $crawler = $this->client->request('GET', '/documents/'.$document->id().'/signed-copy', server: [$this->dialogHeader() => '1']);
        self::assertCount(1, $crawler->filter('#signed-copy-form input[type="file"][name="file"]'));
        $token = (string) $crawler->filter('#signed-copy-form input[name="_token"]')->attr('value');
        $crawler = $this->client->request('POST', '/documents/'.$document->id().'/signed-copy', ['_token' => $token], ['file' => $this->file('not a pdf', 'nda.txt')], server: [$this->dialogHeader() => '1']);
        self::assertResponseStatusCodeSame(422);
        self::assertCount(1, $crawler->filter('#signed-copy-form [aria-invalid="true"]#file'));
        $this->client->request('POST', '/documents/'.$document->id().'/signed-copy', ['_token' => $token], ['file' => $this->file('%PDF-1.4 signed', 'nda-signed.pdf')], server: [$this->dialogHeader() => '1']);
        self::assertSame('/documents/'.$document->id(), $this->location());

        $crawler = $this->client->request('GET', '/documents/'.$document->id());
        // The copy implies it went out.
        self::assertSame('Out for signature', trim($crawler->filter('[data-document-status]')->text()));
        self::assertCount(1, $crawler->filter('[data-document-signed-copy-link]'));
        self::assertCount(0, $crawler->filter('header a[data-document-signed-copy]'));

        foreach ($crawler->filter('header form[data-signer-mark-signed]')->each(static fn (Crawler $form): string => (string) $form->attr('action')) as $action) {
            $this->client->request('POST', $action, ['_token' => $this->token($crawler)]);
            self::assertResponseRedirects('/documents/'.$document->id());
        }

        $crawler = $this->client->request('GET', '/documents/'.$document->id());
        self::assertSame('Completed', trim($crawler->filter('[data-document-status]')->text()));
        self::assertCount(2, $crawler->filter('[data-signer-status="signed"]'));
        self::assertCount(1, $crawler->filter('header form[data-document-again]'));
        self::assertCount(0, $crawler->filter('header form[data-document-cancel]'));
    }

    public function testCancelAsksAndGenerateAgainMakesANewDraft(): void
    {
        $this->signedIn();
        [$nda, $template] = $this->ndaWithTemplate('<h1>Mutual NDA</h1>');
        $document = $this->document($nda, $template, 'NDA with Example Ltd');

        $crawler = $this->client->request('GET', '/documents/'.$document->id());
        $cancel = $crawler->filter('header form[data-document-cancel]');
        self::assertSame('confirm-submit', $cancel->attr('data-controller'));
        $this->post('/documents/'.$document->id().'/cancel', $crawler);
        $crawler = $this->client->followRedirect();
        self::assertSame('Cancelled', trim($crawler->filter('[data-document-status]')->text()));

        $this->post('/documents/'.$document->id().'/again', $crawler);
        $location = (string) $this->client->getResponse()->headers->get('Location');
        self::assertNotSame('/documents/'.$document->id(), $location);
        $crawler = $this->client->followRedirect();
        self::assertSame('Draft', trim($crawler->filter('[data-document-status]')->text()));
    }

    public function testACancelledDocumentGoesToTheTrashWithUndoAndComesBackWithRestore(): void
    {
        $this->signedIn();
        [$nda, $template] = $this->ndaWithTemplate('<h1>Mutual NDA</h1>');
        $contactId = Id::generate();
        $document = $this->document($nda, $template, 'NDA with Example Ltd', $contactId);
        $page = '/documents/'.$document->id();

        $crawler = $this->client->request('GET', $page);
        self::assertCount(0, $crawler->filter('header form[data-document-trash]'), 'Only a cancelled document goes to the trash.');
        $this->post($page.'/cancel', $crawler);
        $crawler = $this->client->followRedirect();
        self::assertCount(1, $crawler->filter('header form[data-document-trash]'));

        $this->post($page.'/trash', $crawler);
        self::assertResponseRedirects('/documents', 303);
        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('[data-document-trashed]', 'NDA with Example Ltd');
        self::assertCount(1, $crawler->filter('[data-document-trashed] form[action="'.$page.'/restore"]'));
        self::assertSelectorTextNotContains('[data-documents]', 'NDA with Example Ltd');
        $crawler = $this->client->request('GET', '/documents/for/contact/'.$contactId);
        self::assertCount(0, $crawler->filter('[data-record-documents] tbody tr'), 'It leaves the documents of the record it belongs to.');
        $this->client->request('GET', '/documents', ['view' => 'trash']);
        self::assertSelectorTextContains('[data-documents]', 'NDA with Example Ltd');

        $crawler = $this->client->request('GET', $page);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-document-in-trash]'));
        self::assertCount(0, $crawler->filter('header form[data-document-again]'));
        self::assertCount(0, $crawler->filter('header form[data-document-trash]'));
        self::assertCount(1, $crawler->filter('header form[data-document-restore]'));
        $this->post($page.'/restore', $crawler);
        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('[data-document-flash="success"]', 'The document was restored.');
        self::assertCount(0, $crawler->filter('[data-document-in-trash]'));
        self::assertCount(1, $crawler->filter('header form[data-document-again]'));
        $this->client->request('GET', '/documents');
        self::assertSelectorTextContains('[data-documents]', 'NDA with Example Ltd');
    }

    public function testTheTrashOfTheListSaysWhenItIsEmpty(): void
    {
        $this->signedIn();
        $this->ndaWithTemplate('<h1>Mutual NDA</h1>');

        $this->client->request('GET', '/documents', ['status' => 'trashed']);
        self::assertResponseRedirects('/documents?view=trash', 303);
        $crawler = $this->client->followRedirect();

        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-documents-trash-empty]'));
        // A filter that keeps none offers to clear it instead.
        self::assertCount(0, $this->client->request('GET', '/documents?view=trash&q=nothing')->filter('[data-documents-trash-empty]'));
    }

    public function testTheNewDocumentDialogTakesSeveralLinksFromTheAddress(): void
    {
        $contacts = new FakeLinkTarget();
        $client = Id::generate();
        $person = Id::generate();
        $contacts->add($client, 'Example Client Ltd');
        $contacts->add($person, 'Jane Example');
        self::getContainer()->set(LinkTargets::class, new LinkTargets([$contacts]));
        $this->signedIn();
        [$nda, $template] = $this->ndaWithTemplate('<h1>Mutual NDA</h1>');

        // A malformed entry and a repeat of the first link are left out.
        $url = '/documents/new?type='.$nda->id().'&link_kind=contact&link_id='.$client.'&links[]=contact:'.$person.'&links[]=Contact:not-an-id&links[]=contact:'.$client;
        $crawler = $this->client->request('GET', $url, server: [$this->dialogHeader() => '1']);
        self::assertResponseIsSuccessful();
        self::assertSame(['Example Client Ltd', 'Jane Example'], $crawler->filter('#document-form [data-document-link] [data-document-link-label]')->each(static fn (Crawler $node): string => $node->text()));
        self::assertSame(['contact:'.$person], $crawler->filter('#document-form input[name="links[]"]')->each(static fn (Crawler $node): string => (string) $node->attr('value')));
        $values = $crawler->filter('#document-form')->form()->getPhpValues();

        $this->client->request('POST', '/documents/new', ['templateId' => $template->id(), 'title' => 'NDA with Example Client Ltd'] + $values, server: [$this->dialogHeader() => '1']);
        $document = $this->em()->getRepository(Document::class)->findOneBy(['title' => 'NDA with Example Client Ltd']);
        self::assertInstanceOf(Document::class, $document);
        $links = $this->em()->getRepository(DocumentLink::class)->findBy(['document' => $document]);
        $pairs = array_map(static fn (DocumentLink $link): string => $link->kind().':'.$link->targetId(), $links);
        sort($pairs);
        $expected = ['contact:'.$client, 'contact:'.$person];
        sort($expected);
        self::assertSame($expected, $pairs);
    }

    public function testALinkToARecordThatIsGoneShowsAsUnavailable(): void
    {
        $this->signedIn();
        [$nda, $template] = $this->ndaWithTemplate('<h1>Mutual NDA</h1>');
        $document = $this->document($nda, $template, 'NDA with Example Ltd', Id::generate());

        $crawler = $this->client->request('GET', '/documents/'.$document->id());

        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-document-links] [data-document-link-unavailable]'));
    }

    public function testTheRecordFragmentListsTheDocumentsOfARecordInsideAFrame(): void
    {
        $this->signedIn();
        [$nda, $template] = $this->ndaWithTemplate('<h1>Mutual NDA</h1>');
        $contactId = Id::generate();
        $this->document($nda, $template, 'NDA with Example Ltd', $contactId);
        $this->document($nda, $template, 'NDA with Another Ltd', Id::generate());
        $url = self::getContainer()->get('router')->generate(RecordDocuments::ROUTE, ['kind' => 'contact', 'id' => $contactId]);
        self::assertSame('/documents/for/contact/'.$contactId, $url);

        // Loaded by a Turbo frame of the contact: the answer is that frame alone, no page around it.
        $crawler = $this->client->request('GET', $url, server: ['HTTP_TURBO_FRAME' => 'contact-tab']);

        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('turbo-frame#contact-tab [data-record-documents]'));
        self::assertCount(0, $crawler->filter('#sidebar'));
        self::assertCount(1, $crawler->filter('[data-record-documents] tbody tr'));
        self::assertSelectorTextContains('[data-record-documents]', 'NDA with Example Ltd');
        self::assertSelectorTextContains('[data-record-documents]', 'Draft');
        $new = $crawler->filter('[data-record-documents] a[data-document-new]');
        self::assertSame('/documents/new?link_kind=contact&link_id='.$contactId, $new->attr('href'));
        self::assertNotNull($new->attr('data-dialog'));

        // The same address is a page of its own.
        $crawler = $this->client->request('GET', $url);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('#sidebar'));
        self::assertCount(1, $crawler->filter('[data-record-documents]'));
    }

    public function testTheDocumentsOfARecordAreAListWithViewsInAFrameOfTheirOwn(): void
    {
        self::assertListWithViews(self::getContainer()->get(RecordDocumentLists::class), 'document_templates.record_documents', ['title', 'type', 'status'], ['all' => false]);
        $this->signedIn();
        [$nda, $template] = $this->ndaWithTemplate('<h1>Mutual NDA</h1>');
        $contactId = Id::generate();
        $this->document($nda, $template, 'NDA with Example Ltd', $contactId);
        $this->document($nda, $template, 'Offer for Example Ltd', $contactId);
        $path = '/documents/for/contact/'.$contactId;

        // In the contact's frame the list sits in a frame of its own, which its steps load in.
        $crawler = $this->client->request('GET', $path, server: ['HTTP_TURBO_FRAME' => 'contact-tab']);
        self::assertCount(1, $crawler->filter('turbo-frame#contact-tab turbo-frame#record-documents:not([target])'));
        self::assertListTable($crawler, 'turbo-frame#record-documents', ['widths' => '']);
        self::assertSame($path, $crawler->filter('turbo-frame#record-documents form[role="search"]')->attr('action'));

        // A step of that frame answers the list alone, without the heading and New document.
        $crawler = $this->client->request('GET', $path.'?q=offer', server: ['HTTP_TURBO_FRAME' => 'record-documents']);
        self::assertCount(1, $crawler->filter('turbo-frame#record-documents'));
        self::assertCount(0, $crawler->filter('[data-document-new]'));
        self::assertSame(['Offer for Example Ltd'], $crawler->filter('tbody tr a[data-row-link]')->each(static fn (Crawler $link): string => trim($link->text())));

        self::assertCount(1, self::applyBuilder($this->client, $path, 'title', 'NDA')->filter('turbo-frame#record-documents tbody tr'));
    }

    /**
     * @return list<string>
     */
    private function titles(Crawler $crawler): array
    {
        return $crawler->filter('[data-documents] tbody tr')->each(static fn (Crawler $row): string => trim($row->filter('[data-row-link]')->first()->text()));
    }

    private function signedIn(): void
    {
        $this->user = $this->browser->seed();
        $this->browser->signIn();
    }

    /**
     * @return array{DocumentType, DocumentTemplate}
     */
    private function ndaWithTemplate(string $body): array
    {
        $type = $this->type('NDA', 'nda');

        return [$type, $this->template($type, 'NDA, English', $body)];
    }

    private function type(string $name, string $code): DocumentType
    {
        $type = new DocumentType($name, $code, true, SignatureLevel::Simple, new \DateTimeImmutable());
        $this->em()->persist($type);
        $this->em()->flush();

        return $type;
    }

    private function template(DocumentType $type, string $name, string $body): DocumentTemplate
    {
        $template = new DocumentTemplate($type, $name, new \DateTimeImmutable());
        $this->em()->persist($template);
        $this->em()->persist(new TemplateVersion($template, 1, $body, new PageSettings(), new \DateTimeImmutable()));
        $this->em()->flush();

        return $template;
    }

    private function document(DocumentType $type, DocumentTemplate $template, string $title, ?string $contactId = null): Document
    {
        $document = new Document($type, $template, $title, $this->user->id(), new \DateTimeImmutable());
        $this->em()->persist($document);
        if (null !== $contactId) {
            $this->em()->persist(new DocumentLink($document, 'contact', $contactId));
        }
        $this->em()->flush();

        return $document;
    }

    private function em(): EntityManagerInterface
    {
        return $this->browser->em();
    }

    private function token(Crawler $crawler): string
    {
        return (string) $crawler->filter('header input[name="_token"]')->first()->attr('value');
    }

    private function post(string $url, Crawler $page): void
    {
        $this->client->request('POST', $url, ['_token' => $this->token($page)]);
    }

    private function location(): string
    {
        $decoded = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertIsArray($decoded, (string) $this->client->getResponse()->getContent());
        self::assertIsString($decoded['location'] ?? null);

        return $decoded['location'];
    }

    private function dialogHeader(): string
    {
        return 'HTTP_'.str_replace('-', '_', strtoupper(DialogRequest::HEADER));
    }

    /**
     * @return array<mixed>
     */
    private function dialogForm(string $url, string $form): array
    {
        $crawler = $this->client->request('GET', $url, server: [$this->dialogHeader() => '1']);
        self::assertResponseIsSuccessful();

        return $crawler->filter($form)->form()->getPhpValues();
    }

    /**
     * @param array<mixed> $values
     */
    private function dialogPost(string $url, array $values): Crawler
    {
        return $this->client->request('POST', $url, $values, server: [$this->dialogHeader() => '1']);
    }

    private function file(string $content, string $name): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'signed');
        self::assertIsString($path);
        file_put_contents($path, $content);
        $this->paths[] = $path;

        return new UploadedFile($path, $name, null, null, true);
    }
}
