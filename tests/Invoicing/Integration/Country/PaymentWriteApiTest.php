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
use Foresi\Invoicing\Application\AllocationRequest;
use Foresi\Invoicing\Application\Api\CancelPaymentInput;
use Foresi\Invoicing\Application\Api\InvoicingRefused;
use Foresi\Invoicing\Application\Api\PaymentWrites;
use Foresi\Invoicing\Application\Api\RecordPaymentInput;
use Foresi\Invoicing\Application\MarkDelivered;
use Foresi\Invoicing\Application\PaymentRequest;
use Foresi\Invoicing\Application\RecordPayment;
use Foresi\Invoicing\Contract\DocumentKind;
use Foresi\Invoicing\Contract\PaymentMethod;
use Foresi\Invoicing\Domain\Invoice;
use Foresi\Invoicing\Domain\Payment;
use Foresi\Invoicing\Domain\PaymentSource;
use Foresi\Invoicing\Domain\Series;
use Foresi\Party\Domain\Address;
use Foresi\Party\Domain\AddressType;
use Foresi\Party\Domain\Party;
use Foresi\Party\Domain\PartyAddress;
use Foresi\Party\Domain\PartyKind;
use Foresi\Shared\Contract\RefusalKind;
use Foresi\Shared\Domain\Currency;
use Foresi\Shared\Domain\Money;
use Foresi\Tests\Shared\Infrastructure\Api\ApiTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * Payments of sales invoices recorded and cancelled over REST and MCP, as the
 * Pay dialog and the invoice's panel do, behind payments:write, for the
 * organisation's own people: what is due by default, never more unless asked,
 * never without an idempotency key, and the tax document of an advance with it.
 */
final class PaymentWriteApiTest extends ApiTestCase
{
    private string $writer;
    private ?string $session = null;
    private int $keys = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->writer = $this->issued([ApiScope::from('payments:write'), ApiScope::from('invoices:write')]);
    }

    public function testWhatIsDueIsRecordedTodayByTheMethodOfTheInvoice(): void
    {
        $invoiceId = $this->invoice();

        $this->record($invoiceId, []);

        self::assertResponseStatusCodeSame(201, (string) $this->client->getResponse()->getContent());
        $paymentId = $this->at('data', 'id');
        self::assertIsString($paymentId);
        self::assertResponseHeaderSame('Location', '/api/v1/payments/'.$paymentId);
        self::assertSame(['amount_minor' => 242_000, 'currency' => 'CZK', 'minor_units' => 2], $this->at('data', 'amount'));
        self::assertSame($this->today()->format('Y-m-d'), $this->at('data', 'received_on'));
        self::assertSame('bank_transfer', $this->at('data', 'method'));
        self::assertSame(['incoming', 'manual', ''], [$this->at('data', 'direction'), $this->at('data', 'source'), $this->at('data', 'note')]);
        self::assertSame($invoiceId, $this->at('data', 'allocations', 0, 'invoice', 'id'));
        self::assertNull($this->at('data', 'tax_document'));
        self::assertFalse($this->at('data', 'tax_document_waiting'));
        $recorded = $this->json()['data'];
        self::assertIsArray($recorded);
        $entries = $this->em()->getRepository(AuditEntry::class)->findBy(['entityClass' => Payment::class, 'entityId' => $paymentId]);
        self::assertNotEmpty($entries);
        self::assertSame([ActorKind::ApiToken, $this->user->id()], [$entries[0]->actorKind(), $entries[0]->userId()]);

        $this->get('/api/v1/payments/'.$paymentId, secret: $this->writer);
        self::assertSame(array_diff_key($recorded, ['tax_document' => true, 'tax_document_waiting' => true]), $this->json()['data']);
        $this->get('/api/v1/invoices/'.$invoiceId, secret: $this->writer);
        self::assertSame('paid', $this->at('data', 'payment_state'));
    }

    public function testPartsAreRecordedUpToWhatIsDueAndNoMoreUnlessAllowed(): void
    {
        $invoiceId = $this->invoice();
        $yesterday = $this->today()->modify('-1 day')->format('Y-m-d');

        $this->record($invoiceId, ['amount' => '1000.50', 'received_on' => $yesterday, 'method' => 'cash', 'note' => 'Paid at the desk.']);

        self::assertResponseStatusCodeSame(201);
        self::assertSame(['amount_minor' => 100_050, 'currency' => 'CZK', 'minor_units' => 2], $this->at('data', 'amount'));
        self::assertSame([$yesterday, 'cash', 'Paid at the desk.'], [$this->at('data', 'received_on'), $this->at('data', 'method'), $this->at('data', 'note')]);

        $this->record($invoiceId, ['amount' => '1419.51']);
        $this->assertProblem(409, 'overpaid', ['detail' => 'The amount is more than is still to pay on the invoice. Send allow_overpayment true when the customer really paid more.']);
        $this->record($invoiceId, ['amount' => '1419.50']);
        self::assertResponseStatusCodeSame(201);
        $this->record($invoiceId, []);
        $this->assertProblem(409, 'already_paid', ['detail' => 'Nothing is left to pay on the invoice, so the payment was not recorded. Send allow_overpayment true with an amount when the customer really paid more.']);
        $this->record($invoiceId, ['amount' => '1']);
        $this->assertProblem(409, 'already_paid', ['detail' => 'Nothing is left to pay on the invoice, so the payment was not recorded. Send allow_overpayment true with an amount when the customer really paid more.']);

        $this->record($invoiceId, ['amount' => '90', 'allow_overpayment' => true]);
        self::assertResponseStatusCodeSame(201);
        self::assertSame(3, $this->payments());
    }

    public function testARetryWithTheSameKeyRecordsOnceOnBothSurfaces(): void
    {
        $invoiceId = $this->invoice();

        $this->record($invoiceId, ['amount' => '100'], 'pay-1');
        self::assertResponseStatusCodeSame(201);
        $first = $this->json();
        $this->record($invoiceId, ['amount' => '100'], 'pay-1');
        self::assertResponseStatusCodeSame(201);
        self::assertResponseHeaderSame('Idempotent-Replayed', 'true');
        self::assertSame($first, $this->json());

        $call = $this->tool('foresi_record_payment', ['invoice_id' => $invoiceId, 'amount' => '100', 'idempotency_key' => 'pay-2']);
        $again = $this->tool('foresi_record_payment', ['invoice_id' => $invoiceId, 'amount' => '100', 'idempotency_key' => 'pay-2']);
        self::assertFalse($call['isError'] ?? false);
        self::assertSame($this->data($call), $this->data($again));
        self::assertTrue(\is_array($again['structuredContent'] ?? null) && true === ($again['structuredContent']['idempotent_replayed'] ?? null));
        self::assertSame(2, $this->payments());
    }

    public function testNothingIsRecordedWithoutAKey(): void
    {
        $invoiceId = $this->invoice();

        $this->send('POST', '/api/v1/invoices/'.$invoiceId.'/payments', ['amount' => '100']);
        $this->assertProblem(400, 'idempotency_key_required', ['parameter' => 'Idempotency-Key']);

        // The schema of the tool requires the key, so the server refuses the call before it runs.
        $this->tool('foresi_whoami', []);
        $error = $this->mcp('tools/call', ['name' => 'foresi_record_payment', 'arguments' => ['invoice_id' => $invoiceId, 'amount' => '100']])['error'] ?? null;
        self::assertIsArray($error);
        self::assertSame(-32602, $error['code']);
        self::assertIsString($error['message']);
        self::assertStringContainsString('idempotency_key', $error['message']);
        self::assertSame(0, $this->payments());
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string, string}>
     */
    public static function unusableValues(): iterable
    {
        yield 'an amount that is no number' => [['amount' => 'a lot'], 'amount', 'amount_invalid'];
        yield 'an amount of more places than the currency' => [['amount' => '1.001'], 'amount', 'amount_invalid'];
        yield 'a negative amount' => [['amount' => '-5'], 'amount', 'amount_invalid'];
        yield 'nothing' => [['amount' => '0'], 'amount', 'amount_invalid'];
        yield 'a day that is no day' => [['received_on' => '2026-02-30'], 'received_on', 'date_invalid'];
        yield 'a day in words' => [['received_on' => 'yesterday'], 'received_on', 'date_invalid'];
    }

    /**
     * @param array<string, mixed> $fields
     */
    #[DataProvider('unusableValues')]
    public function testAValueThatCannotBeUsedIsNamed(array $fields, string $parameter, string $reason): void
    {
        $this->record($this->invoice(), $fields);

        $this->assertProblem(400, 'invalid_parameter', ['parameter' => $parameter, 'reason' => $reason]);
        self::assertSame(0, $this->payments());
    }

    public function testADayAfterTodayIsRefused(): void
    {
        $this->record($this->invoice(), ['received_on' => $this->today()->modify('+2 days')->format('Y-m-d')]);

        $this->assertProblem(400, 'invalid_parameter', ['parameter' => 'received_on', 'reason' => 'future_date']);
    }

    public function testAnInvoiceThatTakesNoPaymentIsRefused(): void
    {
        $trashed = $this->invoice();
        $this->tool('foresi_trash_invoice', ['invoice_id' => $trashed, 'reason' => 'Issued by mistake.']);
        $this->record($trashed, []);
        $this->assertProblem(409, 'trashed', ['detail' => 'The invoice is in the trash; restore it with foresi_restore_invoice first.']);

        $advance = $this->invoice('advance');
        $this->record($advance, ['idempotency_key' => null]);
        $taxDocument = $this->at('data', 'tax_document', 'id');
        self::assertIsString($taxDocument);
        $this->record($taxDocument, []);
        $this->assertProblem(409, 'not_payable', ['detail' => 'The document is paid by its own payment or follows its invoice, such as a tax document on payment or a correction: record the payment on the invoice.']);
        $this->record($taxDocument, ['amount' => '1']);
        $this->assertProblem(409, 'not_payable', ['detail' => 'The document is paid by its own payment or follows its invoice, such as a tax document on payment or a correction: record the payment on the invoice.']);

        $this->record(strtoupper($this->invoice()), ['amount' => '1']);
        self::assertResponseStatusCodeSame(201, 'An id in capitals is the same id.');
        $this->record('01940000-0000-7000-8000-000000000001', []);
        $this->assertProblem(404, 'not_found');
        $this->record('nope', []);
        $this->assertProblem(400, 'invalid_parameter', ['parameter' => 'invoice_id', 'reason' => 'id_invalid']);
    }

    public function testAPaymentOfAnAdvanceIssuesItsTaxDocumentAndItsCancelTrashesIt(): void
    {
        $advanceId = $this->invoice('advance');

        $this->record($advanceId, []);

        self::assertResponseStatusCodeSame(201);
        $paymentId = $this->at('data', 'id');
        self::assertIsString($paymentId);
        $document = $this->at('data', 'tax_document');
        self::assertIsArray($document);
        self::assertIsString($document['id']);
        $taxDocument = $this->em()->find(Invoice::class, $document['id']);
        self::assertInstanceOf(Invoice::class, $taxDocument);
        self::assertSame(DocumentKind::PaymentTaxDocument, $taxDocument->kind());
        self::assertSame($taxDocument->number(), $document['number']);
        self::assertFalse($this->at('data', 'tax_document_waiting'));

        $call = $this->tool('foresi_cancel_payment', ['payment_id' => $paymentId]);

        self::assertFalse($call['isError'] ?? false);
        $cancelled = $this->data($call);
        self::assertIsArray($cancelled);
        self::assertSame([['id' => $document['id'], 'number' => $document['number'], 'trashed' => true]], $cancelled['tax_documents']);
        self::assertIsString($cancelled['cancelled_at']);
        self::assertSame([], $cancelled['allocations']);

        $this->send('POST', '/api/v1/payments/'.$paymentId.'/cancel');
        $this->assertProblem(409, 'cancelled');
        // The advance is due again.
        $this->record($advanceId, []);
        self::assertResponseStatusCodeSame(201);
    }

    public function testATaxDocumentTheCustomerGotStaysWhenThePaymentIsCancelled(): void
    {
        $this->record($this->invoice('advance'), []);
        $paymentId = $this->at('data', 'id');
        self::assertIsString($paymentId);
        $documentId = $this->at('data', 'tax_document', 'id');
        self::assertIsString($documentId);
        $this->flushed(fn (): mixed => self::getContainer()->get(MarkDelivered::class)->mark($documentId));

        $this->send('POST', '/api/v1/payments/'.$paymentId.'/cancel');

        self::assertResponseIsSuccessful();
        self::assertSame([$documentId, false], [$this->at('data', 'tax_documents', 0, 'id'), $this->at('data', 'tax_documents', 0, 'trashed')]);
        self::assertArrayNotHasKey('tax_document', (array) $this->json()['data']);
    }

    public function testATaxDocumentARuleRefusesWaits(): void
    {
        $advanceId = $this->invoice('advance');
        // Without a series to number it in, the tax document is refused and the payment stands.
        $series = Series::standard(DocumentKind::PaymentTaxDocument);
        $series->archive();
        $this->flushed(function () use ($series): void {
            $this->em()->persist($series);
        });

        $this->record($advanceId, []);

        self::assertResponseStatusCodeSame(201);
        self::assertNull($this->at('data', 'tax_document'));
        self::assertTrue($this->at('data', 'tax_document_waiting'));
    }

    public function testAnAdvanceOnWhichNoVatArisesWaitsForNothing(): void
    {
        $consumer = $this->flushed(function (): Party {
            $person = new Party(PartyKind::Person, 'Jana Example', null, null, '');
            $this->em()->persist($person);
            $this->em()->persist(new PartyAddress($person, AddressType::Billing, new Address('Home Street 1', 'Home City', '100 00', 'CZ')));

            return $person;
        });

        $this->record($this->invoice('advance', $consumer->id()), []);

        self::assertResponseStatusCodeSame(201);
        self::assertNull($this->at('data', 'tax_document'));
        self::assertFalse($this->at('data', 'tax_document_waiting'));
    }

    public function testAPaymentFromTheBankIsUndoneOnTheBankScreenOnly(): void
    {
        $invoiceId = $this->invoice();
        $czk = Money::of('100.00', Currency::of('CZK'));
        $payment = $this->flushed(fn (): Payment => self::getContainer()->get(RecordPayment::class)->record(new PaymentRequest($this->today(), $czk, PaymentMethod::BankTransfer, PaymentSource::BankMovement, '01940000-0000-7000-8000-0000000000bb', '', [new AllocationRequest($invoiceId, $czk)])));

        $this->send('POST', '/api/v1/payments/'.$payment->id().'/cancel');

        $this->assertProblem(409, 'bank_matched');
        $this->send('POST', '/api/v1/payments/01940000-0000-7000-8000-000000000001/cancel');
        $this->assertProblem(404, 'not_found');
        $this->send('POST', '/api/v1/payments/nope/cancel');
        $this->assertProblem(400, 'invalid_parameter', ['parameter' => 'payment_id', 'reason' => 'id_invalid']);
    }

    public function testTokensWithoutTheWriteScopeOfPaymentsAreRefused(): void
    {
        $invoiceId = $this->invoice();
        $this->record($invoiceId, ['amount' => '100']);
        $paymentId = $this->at('data', 'id');
        self::assertIsString($paymentId);

        foreach ([[ApiScope::from('payments:read')], [ApiScope::from('invoices:write')]] as $scopes) {
            $secret = $this->issued($scopes);
            $this->send('POST', '/api/v1/invoices/'.$invoiceId.'/payments', ['amount' => '100'], $secret, 'scope-'.$this->keys++);
            $this->assertProblem(403, 'insufficient_scope');
            $this->send('POST', '/api/v1/payments/'.$paymentId.'/cancel', secret: $secret);
            $this->assertProblem(403, 'insufficient_scope');
        }
        self::assertSame(1, $this->payments());
    }

    public function testAGuestRecordsAndCancelsNothing(): void
    {
        $invoiceId = $this->invoice();
        $this->record($invoiceId, ['amount' => '100']);
        $paymentId = $this->at('data', 'id');
        self::assertIsString($paymentId);
        $guest = $this->fixtures->user('guest@example.com');
        $this->fixtures->join($guest, Role::Guest);
        $writes = self::getContainer()->get(PaymentWrites::class);

        foreach ([fn (): mixed => $writes->record(new RecordPaymentInput($invoiceId, '100')), fn (): mixed => $writes->cancel(new CancelPaymentInput($paymentId))] as $write) {
            try {
                $this->asUser($guest, $write);
                self::fail('A guest wrote a payment.');
            } catch (InvoicingRefused $refused) {
                self::assertSame(['forbidden', RefusalKind::Forbidden], [$refused->reason(), $refused->kind()]);
            }
        }
        self::assertSame(1, $this->payments());
        self::assertFalse($this->em()->getRepository(Payment::class)->findAll()[0]->isCancelled());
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

    private function today(): \DateTimeImmutable
    {
        return new \DateTimeImmutable(new \DateTimeImmutable('now', new \DateTimeZone('Europe/Prague'))->format('Y-m-d'));
    }

    private function invoice(string $kind = 'invoice', ?string $customerId = null): string
    {
        $this->send('POST', '/api/v1/invoices', [
            'kind' => $kind,
            'customer_id' => $customerId ?? $this->customerId,
            'issue_date' => $this->today()->modify('-3 days')->format('Y-m-d'),
            'lines' => [['text' => 'Consulting', 'unit_price' => '1000.00', 'quantity' => '2', 'unit' => 'h']],
        ]);
        self::assertResponseStatusCodeSame(201, (string) $this->client->getResponse()->getContent());
        $id = $this->at('data', 'id');
        self::assertIsString($id);

        return $id;
    }

    /**
     * Records with a new key, unless the fields name one.
     *
     * @param array<string, mixed> $fields
     */
    private function record(string $invoiceId, array $fields, ?string $key = null): void
    {
        $key ??= 'payment-'.$this->keys++;
        unset($fields['idempotency_key']);
        $this->send('POST', '/api/v1/invoices/'.$invoiceId.'/payments', $fields, idempotencyKey: $key);
    }

    private function payments(): int
    {
        return \count($this->em()->getRepository(Payment::class)->findAll());
    }

    /**
     * @param array<mixed> $result
     */
    private function data(array $result): mixed
    {
        return \is_array($result['structuredContent'] ?? null) ? $result['structuredContent']['data'] ?? null : null;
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
