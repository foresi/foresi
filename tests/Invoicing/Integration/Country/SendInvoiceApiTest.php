<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Invoicing\Integration\Country;

use Foresi\Audit\Domain\ActorKind;
use Foresi\Audit\Domain\AuditEntry;
use Foresi\Identity\Domain\ApiScope;
use Foresi\Identity\Domain\Role;
use Foresi\Identity\Domain\User;
use Foresi\Identity\Infrastructure\Security\SecurityUser;
use Foresi\Invoicing\Application\Api\InvoicingRefused;
use Foresi\Invoicing\Application\Api\SendInvoiceInput;
use Foresi\Invoicing\Application\Api\SendWrites;
use Foresi\Invoicing\Application\DocumentLinks;
use Foresi\Invoicing\Application\MailServers;
use Foresi\Invoicing\Contract\MailSecrets;
use Foresi\Invoicing\Domain\FirmMailServer;
use Foresi\Invoicing\Domain\InvoiceSend;
use Foresi\Invoicing\Domain\MailEncryption;
use Foresi\Invoicing\Infrastructure\Mail\RouterDocumentLinks;
use Foresi\Party\Contract\RestrictedContacts;
use Foresi\Party\Domain\EmailPurpose;
use Foresi\Party\Domain\Party;
use Foresi\Party\Domain\PartyEmail;
use Foresi\Shared\Contract\RefusalKind;
use Foresi\Tests\Invoicing\Application\DocumentLinkRoutes;
use Foresi\Tests\Shared\Infrastructure\Api\ApiTestCase;
use Foresi\Tests\Support\Mail\RecordingMailGateway;
use Foresi\Tests\Support\Messenger\RunMessages;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Routing\Generator\UrlGenerator;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * Sales documents e-mailed over REST and MCP by the use case of the send dialog,
 * behind invoice_sends:write, for the organisation's own people: to addresses of
 * the customer's contact only, never twice unless asked, never without an
 * idempotency key, and their sends read behind invoice_sends:read.
 */
final class SendInvoiceApiTest extends ApiTestCase
{
    private const string NOT_SENT_AGAIN = 'The document was e-mailed already or waits to be; foresi_list_invoice_sends shows its sends. Send resend true only when the person wants it e-mailed again.';

    private string $writer;
    private ?string $session = null;
    private int $keys = 0;
    private InMemoryTransport $mailQueue;

    protected function setUp(): void
    {
        parent::setUp();
        RecordingMailGateway::reset();
        $this->writer = $this->issued([ApiScope::from('invoice_sends:write'), ApiScope::from('invoices:write')]);
        $queue = self::getContainer()->get('messenger.transport.mail');
        self::assertInstanceOf(InMemoryTransport::class, $queue);
        $this->mailQueue = $queue;
        $this->flushed(function (): void {
            $secrets = self::getContainer()->get(MailSecrets::class);
            self::getContainer()->get(MailServers::class)->save(FirmMailServer::define('smtp.example.com', 587, MailEncryption::Starttls, 'invoices@example.com', $secrets->seal('correct-horse-battery'), 'invoices@example.com', 'Example Firm'));
        });
    }

    protected function tearDown(): void
    {
        RecordingMailGateway::reset();
        parent::tearDown();
    }

    public function testTheContactsAddressesGetTheFirmsTemplateAndTheFirmACopy(): void
    {
        $invoiceId = $this->invoice();
        $this->contactEmail('accounts@example.com', EmailPurpose::Copy);

        $this->sendInvoice($invoiceId, []);

        self::assertResponseStatusCodeSame(202, (string) $this->client->getResponse()->getContent());
        self::assertResponseHeaderSame('Location', '/api/v1/invoices/'.$invoiceId.'/sends');
        $sendId = $this->at('data', 'id');
        self::assertIsString($sendId);
        $number = $this->at('data', 'document_number');
        self::assertIsString($number);
        self::assertSame([$invoiceId, 'invoice', null, 'queued'], [$this->at('data', 'invoice_id'), $this->at('data', 'purpose'), $this->at('data', 'reminder_step'), $this->at('data', 'status')]);
        self::assertSame([['billing@example.com'], ['accounts@example.com'], $this->user->email()], [$this->at('data', 'to'), $this->at('data', 'cc'), $this->at('data', 'copy_to')]);
        $subject = $this->at('data', 'subject');
        self::assertIsString($subject);
        self::assertStringContainsString($number, $subject);
        $text = $this->at('data', 'text');
        self::assertIsString($text);
        self::assertStringContainsString('{link}', $text);
        self::assertIsString($this->at('data', 'queued_at'));
        self::assertSame([null, null, null, 0, null, null, 0], [$this->at('data', 'sent_at'), $this->at('data', 'failed_at'), $this->at('data', 'cancelled_at'), $this->at('data', 'attempts'), $this->at('data', 'error_code'), $this->at('data', 'first_opened_at'), $this->at('data', 'opened')]);
        $queued = $this->json()['data'];
        self::assertIsArray($queued);
        $entries = $this->em()->getRepository(AuditEntry::class)->findBy(['entityClass' => InvoiceSend::class, 'entityId' => $sendId]);
        self::assertNotEmpty($entries);
        self::assertSame([ActorKind::ApiToken, $this->user->id()], [$entries[0]->actorKind(), $entries[0]->userId()]);
        // Queued after the commit; the next request starts the in-memory queue afresh, so the worker runs now.
        self::assertCount(1, $this->mailQueue->getSent());
        new RunMessages($this->mailQueue, self::getContainer()->get(MessageBusInterface::class))->run();
        $messages = new RecordingMailGateway()->messages();
        self::assertSame([['billing@example.com'], ['accounts@example.com'], $subject], [$messages[0]->to, $messages[0]->cc, $messages[0]->subject]);

        $this->get('/api/v1/invoices/'.$invoiceId.'/sends', secret: $this->writer);
        self::assertResponseIsSuccessful();
        $listed = $this->json()['data'];
        self::assertIsArray($listed);
        self::assertCount(1, $listed);
        self::assertIsArray($listed[0]);
        self::assertSame('sent', $listed[0]['status']);
        self::assertIsString($listed[0]['sent_at']);
        $unchanged = ['status' => true, 'sent_at' => true];
        self::assertSame(array_diff_key($queued, $unchanged), array_diff_key($listed[0], $unchanged));
        $tool = $this->tool('foresi_list_invoice_sends', ['invoice_id' => $invoiceId]);
        self::assertFalse($tool['isError'] ?? false);
        self::assertSame($listed, $this->data($tool));
        self::assertStringContainsString("\n\nThe sends of the document, oldest first.\n\n", $this->summary($tool));
        $this->get('/api/v1/invoices/'.$invoiceId, secret: $this->writer);
        self::assertIsString($this->at('data', 'sent_at'), 'the invoice counts as sent');
    }

    public function testTheCallerNamesAddressesOfTheContactASubjectAndAText(): void
    {
        $invoiceId = $this->invoice();
        $this->contactEmail('office@example.com', EmailPurpose::General);
        $this->contactEmail('accounts@example.com', EmailPurpose::Copy);

        $this->sendInvoice($invoiceId, ['to' => ['Office@example.com'], 'cc' => [], 'subject' => 'Your invoice', 'text' => "Hello,\n\nhere it is: {link}"]);

        self::assertResponseStatusCodeSame(202);
        self::assertSame([['Office@example.com'], [], 'Your invoice', "Hello,\n\nhere it is: {link}"], [$this->at('data', 'to'), $this->at('data', 'cc'), $this->at('data', 'subject'), $this->at('data', 'text')]);
    }

    public function testAnInvoiceIsSentOnceUnlessAResendIsAsked(): void
    {
        $invoiceId = $this->invoice();
        $this->sendInvoice($invoiceId, []);
        self::assertResponseStatusCodeSame(202);

        $this->sendInvoice($invoiceId, []);
        $this->assertProblem(409, 'already_sent', ['detail' => self::NOT_SENT_AGAIN]);
        $call = $this->tool('foresi_send_invoice', ['invoice_id' => $invoiceId, 'idempotency_key' => 'mcp-1']);
        self::assertTrue($call['isError'] ?? false);
        self::assertSame('already_sent', $this->code($call));

        $this->sendInvoice($invoiceId, ['resend' => true]);
        self::assertResponseStatusCodeSame(202);
        $call = $this->tool('foresi_send_invoice', ['invoice_id' => $invoiceId, 'resend' => true, 'idempotency_key' => 'mcp-2']);
        self::assertFalse($call['isError'] ?? false);
        $sent = $this->data($call);
        self::assertIsArray($sent);
        self::assertSame(['queued', ['billing@example.com']], [$sent['status'], $sent['to']]);
        self::assertStringContainsString("\n\nQueued the document to be e-mailed.\n\n", $this->summary($call));
        self::assertSame(3, $this->sends());
    }

    public function testARetryWithTheSameKeySendsOnce(): void
    {
        $invoiceId = $this->invoice();

        $this->sendInvoice($invoiceId, [], 'send-1');
        self::assertResponseStatusCodeSame(202);
        self::assertCount(1, $this->mailQueue->getSent());
        $first = $this->json();
        $this->sendInvoice($invoiceId, [], 'send-1');
        self::assertResponseStatusCodeSame(202);
        self::assertResponseHeaderSame('Idempotent-Replayed', 'true');
        self::assertSame($first, $this->json());
        self::assertSame(1, $this->sends());
    }

    public function testNothingIsSentWithoutAKey(): void
    {
        $invoiceId = $this->invoice();

        $this->send('POST', '/api/v1/invoices/'.$invoiceId.'/send', []);
        $this->assertProblem(400, 'idempotency_key_required', ['parameter' => 'Idempotency-Key']);

        // The schema of the tool requires the key, so the server refuses the call before it runs.
        $this->tool('foresi_whoami', []);
        $error = $this->mcp('tools/call', ['name' => 'foresi_send_invoice', 'arguments' => ['invoice_id' => $invoiceId]])['error'] ?? null;
        self::assertIsArray($error);
        self::assertSame(-32602, $error['code']);
        self::assertIsString($error['message']);
        self::assertStringContainsString('idempotency_key', $error['message']);
        self::assertSame(0, $this->sends());
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string, string, string}>
     */
    public static function unusableRecipients(): iterable
    {
        $notOfContact = 'Every address must be one the customer\'s contact holds; leave to and cc out to use its addresses for invoices.';
        yield 'an address the contact does not hold' => [['to' => ['stranger@example.com']], 'to', 'recipient_not_of_contact', $notOfContact];
        yield 'a second address the contact does not hold' => [['to' => ['billing@example.com', 'stranger@example.com']], 'to', 'recipient_not_of_contact', $notOfContact];
        yield 'a copy to an address the contact does not hold' => [['cc' => ['stranger@example.com']], 'cc', 'recipient_not_of_contact', $notOfContact];
        yield 'no address' => [['to' => []], 'to', 'no_recipient', 'There is no address to send to: the customer\'s contact has no address for invoices, so name one of its addresses in to.'];
        yield 'no address only blanks' => [['to' => [' ']], 'to', 'no_recipient', 'There is no address to send to: the customer\'s contact has no address for invoices, so name one of its addresses in to.'];
        yield 'an address that is none' => [['to' => ['billing@']], 'to', 'recipient_invalid', 'An address is not a valid e-mail address.'];
        yield 'a copy to an address that is none' => [['cc' => ['billing@']], 'cc', 'recipient_invalid', 'An address is not a valid e-mail address.'];
        yield 'the link in the subject' => [['subject' => 'Invoice {link}'], 'subject', 'subject_invalid', 'The subject must not be blank or hold a line break or {link}.'];
        yield 'a blank subject' => [['subject' => ' '], 'subject', 'subject_invalid', 'The subject must not be blank or hold a line break or {link}.'];
    }

    /**
     * @param array<string, mixed> $fields
     */
    #[DataProvider('unusableRecipients')]
    public function testWhatCannotBeSentToIsNamed(array $fields, string $parameter, string $reason, string $detail): void
    {
        $this->sendInvoice($this->invoice(), $fields);

        $this->assertProblem(400, 'invalid_parameter', ['parameter' => $parameter, 'reason' => $reason, 'detail' => $detail]);
        self::assertSame(0, $this->sends());
    }

    public function testAContactWithoutAnAddressForInvoicesNeedsOneNamed(): void
    {
        $customer = $this->flushed(function (): Party {
            $party = $this->em()->find(Party::class, $this->customerId);
            self::assertInstanceOf(Party::class, $party);
            foreach ($this->em()->getRepository(PartyEmail::class)->findBy(['party' => $party]) as $email) {
                $this->em()->remove($email);
            }

            return $party;
        });

        $this->sendInvoice($this->invoice(customerId: $customer->id()), []);

        $this->assertProblem(400, 'invalid_parameter', ['parameter' => 'to', 'reason' => 'no_recipient']);
    }

    public function testMoreThanFifteenAddressesAreRefused(): void
    {
        $addresses = [];
        for ($i = 1; $i <= 16; ++$i) {
            $addresses[] = 'billing'.$i.'@example.com';
            $this->contactEmail('billing'.$i.'@example.com', EmailPurpose::Invoices);
        }

        $this->sendInvoice($this->invoice(), ['to' => \array_slice($addresses, 0, 10), 'cc' => \array_slice($addresses, 10)]);

        $this->assertProblem(400, 'invalid_parameter', ['parameter' => 'to', 'reason' => 'too_many_recipients', 'detail' => 'At most 15 addresses in to and cc together.']);
    }

    public function testADocumentThatCannotBeSentIsRefused(): void
    {
        $trashed = $this->invoice();
        $this->tool('foresi_trash_invoice', ['invoice_id' => $trashed, 'reason' => 'Issued by mistake.']);
        $this->sendInvoice($trashed, []);
        $this->assertProblem(409, 'trashed', ['detail' => 'The document is in the trash; restore it with foresi_restore_invoice first.']);

        $this->sendInvoice(strtoupper($this->invoice()), []);
        self::assertResponseStatusCodeSame(202, 'An id in capitals is the same id.');
        $this->sendInvoice('01940000-0000-7000-8000-000000000001', []);
        $this->assertProblem(404, 'not_found');
        $this->sendInvoice('nope', []);
        $this->assertProblem(400, 'invalid_parameter', ['parameter' => 'invoice_id', 'reason' => 'id_invalid']);
        self::assertSame(1, $this->sends());
    }

    public function testWithoutAMailServerNothingIsSent(): void
    {
        $invoiceId = $this->invoice();
        $this->em()->getConnection()->executeStatement('DELETE FROM firm_mail_server');
        $this->em()->clear();

        $this->sendInvoice($invoiceId, []);

        $this->assertProblem(409, 'no_mail_server', ['detail' => 'The firm has no mail server, so Foresi sends no e-mail; an owner sets one up in Foresi among the e-mail settings of the firm. When the customer got the document another way, mark it sent with foresi_mark_invoice_sent.']);
    }

    public function testARestrictedCustomerIsSentNothing(): void
    {
        $invoiceId = $this->invoice();
        self::getContainer()->get(RestrictedContacts::class)->restrict([$this->customerId], new \DateTimeImmutable('2026-01-01'), null);
        $this->em()->flush();
        $this->em()->clear();

        $this->sendInvoice($invoiceId, []);

        $this->assertProblem(409, 'contact_restricted', ['detail' => 'The customer\'s contact is restricted on a person\'s request to erase their data, so the firm sends it no e-mail; the document stays and payments of it are still recorded.']);
        self::assertSame(0, $this->sends());
    }

    public function testAnInstallationWithoutItsScreensSendsThePdfWhateverItsAddress(): void
    {
        $container = self::getContainer();
        // A local address would refuse a link; without the screens there is none to refuse.
        $container->set(DocumentLinks::class, new RouterDocumentLinks(new UrlGenerator(new RouteCollection(), new RequestContext()), 'http://localhost', false));

        $this->sendInvoice($this->invoice(), []);

        self::assertResponseStatusCodeSame(202, (string) $this->client->getResponse()->getContent());
        self::assertSame(1, $this->sends());
    }

    public function testAnInstallationTheCustomerCouldNotOpenSendsNothing(): void
    {
        $container = self::getContainer();
        $container->set(DocumentLinks::class, new RouterDocumentLinks(DocumentLinkRoutes::generator($container->get(UrlGeneratorInterface::class)), 'http://localhost', false));

        $this->sendInvoice($this->invoice(), []);

        $this->assertProblem(409, 'local_link_base', ['detail' => 'The address of this installation (DEFAULT_URI) is a local one the customer could not open, so nothing is e-mailed; its operator sets the public address.']);
        self::assertSame(0, $this->sends());
    }

    public function testAnInstallationWithoutHttpsSendsNothing(): void
    {
        $container = self::getContainer();
        $container->set(DocumentLinks::class, new RouterDocumentLinks(DocumentLinkRoutes::generator($container->get(UrlGeneratorInterface::class)), 'http://invoices.example.com', false, 'prod'));

        $this->sendInvoice($this->invoice(), []);

        $this->assertProblem(409, 'insecure_link_base', ['detail' => 'The address of this installation (DEFAULT_URI) is not https, so nothing is e-mailed; its operator sets an https address.']);
        self::assertSame(0, $this->sends());
    }

    public function testAnUndrawableDocumentIsRefused(): void
    {
        $invoiceId = $this->invoice();
        $this->em()->getConnection()->executeStatement("UPDATE invoice SET issuer_address_country_code = 'XX' WHERE id = ?", [$invoiceId]);
        $this->em()->clear();

        $this->sendInvoice($invoiceId, []);

        $this->assertProblem(409, 'undrawable', ['detail' => 'The PDF of the document cannot be drawn, such as for a firm in a country Foresi has no invoicing rules for.']);
    }

    public function testASpentBudgetIsTooManyRequests(): void
    {
        $invoiceId = $this->invoice();
        self::getContainer()->get('test.invoice_send_firm_limiter')->create('instance')->consume(500);

        $this->sendInvoice($invoiceId, []);
        $this->assertProblem(429, 'rate_limited', ['detail' => 'Too many documents were sent in a short while, by this person or on the whole installation; try again later.']);
        $call = $this->tool('foresi_send_invoice', ['invoice_id' => $invoiceId, 'idempotency_key' => 'budget']);
        self::assertSame('rate_limited', $this->code($call));
        self::assertSame(0, $this->sends());
    }

    public function testTokensWithoutTheScopesOfSendsAreRefused(): void
    {
        $invoiceId = $this->invoice();

        foreach ([[ApiScope::from('invoices:write')], [ApiScope::from('invoice_sends:read')]] as $scopes) {
            $this->send('POST', '/api/v1/invoices/'.$invoiceId.'/send', [], $this->issued($scopes), 'scope-'.$this->keys++);
            $this->assertProblem(403, 'insufficient_scope');
        }
        $this->get('/api/v1/invoices/'.$invoiceId.'/sends', secret: $this->issued([ApiScope::from('invoices:write')]));
        $this->assertProblem(403, 'insufficient_scope');
        $this->get('/api/v1/invoices/'.$invoiceId.'/sends', secret: $this->issued([ApiScope::from('invoice_sends:read')]));
        self::assertResponseIsSuccessful();
        self::assertSame([], $this->json()['data']);
        self::assertSame(0, $this->sends());
    }

    public function testTheSendsOfAnUnknownDocumentAreNotFound(): void
    {
        $this->get('/api/v1/invoices/01940000-0000-7000-8000-000000000001/sends', secret: $this->writer);
        $this->assertProblem(404, 'not_found');
        $this->get('/api/v1/invoices/nope/sends', secret: $this->writer);
        $this->assertProblem(400, 'invalid_parameter', ['parameter' => 'invoice_id', 'reason' => 'id_invalid']);

        $listed = $this->tool('foresi_list_invoice_sends', ['invoice_id' => $this->invoice()]);
        self::assertSame([], $this->data($listed));
        self::assertStringContainsString("\n\nThe document was never e-mailed.\n\n", $this->summary($listed));
        $unknown = $this->tool('foresi_list_invoice_sends', ['invoice_id' => '01940000-0000-7000-8000-000000000001']);
        self::assertSame('not_found', $this->code($unknown));
    }

    public function testAGuestSendsAndReadsNothing(): void
    {
        $invoiceId = $this->invoice();
        $guest = $this->fixtures->user('guest@example.com');
        $this->fixtures->join($guest, Role::Guest);
        $writes = self::getContainer()->get(SendWrites::class);

        foreach ([fn (): mixed => $writes->send(new SendInvoiceInput($invoiceId)), fn (): mixed => $writes->sends($invoiceId)] as $work) {
            try {
                $this->asUser($guest, $work);
                self::fail('A guest sent or read a send.');
            } catch (InvoicingRefused $refused) {
                self::assertSame(['forbidden', RefusalKind::Forbidden], [$refused->reason(), $refused->kind()]);
            }
        }
        self::assertSame(0, $this->sends());
    }

    private function contactEmail(string $address, EmailPurpose $purpose): void
    {
        $this->flushed(function () use ($address, $purpose): void {
            $party = $this->em()->find(Party::class, $this->customerId);
            self::assertInstanceOf(Party::class, $party);
            $this->em()->persist(new PartyEmail($party, $address, $purpose));
        });
    }

    /**
     * @param \Closure(): mixed $work
     */
    private function asUser(User $user, \Closure $work): mixed
    {
        $tokens = self::getContainer()->get(TokenStorageInterface::class);
        $tokens->setToken(new UsernamePasswordToken(SecurityUser::fromUser($user), 'main', ['ROLE_USER']));
        try {
            return $work();
        } finally {
            $tokens->setToken(null);
        }
    }

    private function invoice(?string $customerId = null): string
    {
        $issued = new \DateTimeImmutable('now', new \DateTimeZone('Europe/Prague'))->modify('-3 days')->format('Y-m-d');
        $this->send('POST', '/api/v1/invoices', [
            'customer_id' => $customerId ?? $this->customerId,
            'issue_date' => $issued,
            'lines' => [['text' => 'Consulting', 'unit_price' => '1000.00', 'quantity' => '2', 'unit' => 'h']],
        ]);
        self::assertResponseStatusCodeSame(201, (string) $this->client->getResponse()->getContent());
        $id = $this->at('data', 'id');
        self::assertIsString($id);

        return $id;
    }

    /**
     * Sends with a new key, unless one is named.
     *
     * @param array<string, mixed> $fields
     */
    private function sendInvoice(string $invoiceId, array $fields, ?string $key = null): void
    {
        $this->send('POST', '/api/v1/invoices/'.$invoiceId.'/send', $fields, idempotencyKey: $key ?? 'send-'.$this->keys++);
    }

    private function sends(): int
    {
        return \count($this->em()->getRepository(InvoiceSend::class)->findAll());
    }

    /**
     * @param array<mixed> $result
     */
    private function data(array $result): mixed
    {
        return \is_array($result['structuredContent'] ?? null) ? $result['structuredContent']['data'] ?? null : null;
    }

    /**
     * @param array<mixed> $result
     */
    private function summary(array $result): string
    {
        $content = \is_array($result['content'] ?? null) ? $result['content'][0] ?? null : null;

        return \is_array($content) && \is_string($content['text'] ?? null) ? $content['text'] : '';
    }

    /**
     * @param array<mixed> $result
     */
    private function code(array $result): mixed
    {
        $error = \is_array($result['structuredContent'] ?? null) ? $result['structuredContent']['error'] ?? null : null;

        return \is_array($error) ? $error['code'] ?? null : null;
    }

    /**
     * @param array<string, mixed>|null $body
     */
    private function send(string $method, string $path, ?array $body = null, ?string $secret = null, ?string $idempotencyKey = null): void
    {
        $this->client->request($method, $path, server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.($secret ?? $this->writer),
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
        ] + (null === $idempotencyKey ? [] : ['HTTP_IDEMPOTENCY_KEY' => $idempotencyKey]), content: null === $body ? null : json_encode((object) $body, \JSON_THROW_ON_ERROR));
    }

    /**
     * @param array<string, mixed> $arguments
     *
     * @return array<mixed>
     */
    private function tool(string $name, array $arguments): array
    {
        if (null === $this->session) {
            $this->mcp('initialize', ['protocolVersion' => '2025-06-18', 'capabilities' => new \stdClass(), 'clientInfo' => ['name' => 'test', 'version' => '1.0']]);
        }
        $result = $this->mcp('tools/call', ['name' => $name, 'arguments' => $arguments])['result'] ?? null;
        self::assertIsArray($result);

        return $result;
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return array<mixed>
     */
    private function mcp(string $method, array $params = []): array
    {
        $server = [
            'HTTP_AUTHORIZATION' => 'Bearer '.$this->writer,
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json, text/event-stream',
            'HTTP_MCP_PROTOCOL_VERSION' => '2025-06-18',
        ];
        if (null !== $this->session) {
            $server['HTTP_MCP_SESSION_ID'] = $this->session;
        }
        $this->client->request('POST', '/mcp', server: $server, content: json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params], \JSON_THROW_ON_ERROR));
        self::assertResponseIsSuccessful();
        $this->session ??= $this->client->getResponse()->headers->get('Mcp-Session-Id');
        $body = json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($body);

        return $body;
    }
}
