<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Party\Infrastructure\Api;

use Foresi\Audit\Domain\ActorKind;
use Foresi\Audit\Domain\AuditEntry;
use Foresi\Country\CountryBundle;
use Foresi\Identity\Application\ManageApiTokens;
use Foresi\Identity\Domain\ApiScope;
use Foresi\Identity\Domain\Membership;
use Foresi\Identity\Domain\Role;
use Foresi\Invoicing\Domain\Invoice;
use Foresi\Invoicing\InvoicingBundle;
use Foresi\Party\Domain\FirmBankAccount;
use Foresi\Party\Domain\Party;
use Foresi\Tests\Shared\Infrastructure\Api\ApiTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The firm's bank accounts read and added over REST by the owner with
 * firm_bank_accounts, as the bank settings page does it; never an MCP tool.
 */
final class FirmBankAccountApiTest extends ApiTestCase
{
    private const string SECOND_IBAN = 'CZ5508000000001234567899';

    private string $owner;
    private string $ownerId;
    private ?string $session = null;

    protected function setUp(): void
    {
        parent::setUp();
        $owner = $this->fixtures->user('owner@example.com');
        $this->fixtures->join($owner, Role::Owner);
        $this->ownerId = $owner->id();
        $this->owner = $this->flushed(fn (): string => self::getContainer()->get(ManageApiTokens::class)->issueAsOperator($owner->id(), 'Setup', $this->withInvoices(ApiScope::from('firm_bank_accounts:write')))->secret);
    }

    public function testTheOwnerAddsTheFirstAccountAndItIsPrimary(): void
    {
        $this->withoutAccounts();

        $this->send($this->owner, 'POST', '/api/v1/firm/bank-accounts', ['account' => ' '.$this->domesticAccount().' ', 'currency' => 'CZK', 'label' => ' Main ']);

        self::assertResponseStatusCodeSame(201, (string) $this->client->getResponse()->getContent());
        $created = $this->json()['data'];
        self::assertIsArray($created);
        self::assertIsString($created['id']);
        self::assertSame(['iban' => self::IBAN, 'currency' => 'CZK', 'label' => 'Main', 'primary' => true, 'archived' => false], array_diff_key($created, ['id' => true]));
        self::assertSame('/api/v1/firm/bank-accounts/'.$created['id'], $this->client->getResponse()->headers->get('Location'));

        $this->get('/api/v1/firm/bank-accounts/'.$created['id'], secret: $this->owner);
        self::assertSame($created, $this->json()['data']);

        $entries = $this->em()->getRepository(AuditEntry::class)->findBy(['entityClass' => FirmBankAccount::class, 'entityId' => $created['id']]);
        self::assertCount(1, $entries);
        self::assertSame([ActorKind::ApiToken, $this->ownerId], [$entries[0]->actorKind(), $entries[0]->userId()]);
    }

    public function testALaterAccountIsNeverPrimaryAndInvoicesKeepTheFirst(): void
    {
        $this->send($this->owner, 'POST', '/api/v1/firm/bank-accounts', ['account' => self::SECOND_IBAN, 'currency' => 'CZK']);

        self::assertResponseStatusCodeSame(201, (string) $this->client->getResponse()->getContent());
        self::assertSame([self::SECOND_IBAN, '', false], [$this->at('data', 'iban'), $this->at('data', 'label'), $this->at('data', 'primary')]);

        $this->get('/api/v1/firm/bank-accounts', secret: $this->owner);
        self::assertResponseIsSuccessful();
        self::assertSame([[self::IBAN, true], [self::SECOND_IBAN, false]], array_map(static fn (array $account): array => [$account['iban'], $account['primary']], $this->list($this->json()['data'])));

        if (!class_exists(InvoicingBundle::class)) {
            self::markTestSkipped('The invoicing module, which issues to the primary account, is not installed.');
        }
        $today = new \DateTimeImmutable('today')->format('Y-m-d');
        $this->send($this->owner, 'POST', '/api/v1/invoices', ['customer_id' => $this->customerId, 'issue_date' => $today, 'payment_method' => 'bank_transfer', 'lines' => [['text' => 'Design', 'unit_price' => '1000.00', 'unit' => 'h']]]);
        self::assertResponseStatusCodeSame(201, (string) $this->client->getResponse()->getContent());
        $invoice = $this->em()->find(Invoice::class, $this->at('data', 'id'));
        self::assertInstanceOf(Invoice::class, $invoice);
        self::assertSame(self::IBAN, $invoice->bankAccount());
    }

    public function testTheListShowsArchivedAccounts(): void
    {
        $this->send($this->owner, 'POST', '/api/v1/firm/bank-accounts', ['account' => self::SECOND_IBAN, 'currency' => 'EUR']);
        $this->em()->getConnection()->executeStatement('UPDATE firm_bank_account SET archived_at = CURRENT_TIMESTAMP WHERE iban = :iban', ['iban' => self::SECOND_IBAN]);
        $this->em()->clear();

        $this->get('/api/v1/firm/bank-accounts', secret: $this->owner);

        self::assertSame([[self::IBAN, 'CZK', false], [self::SECOND_IBAN, 'EUR', true]], array_map(static fn (array $account): array => [$account['iban'], $account['currency'], $account['archived']], $this->list($this->json()['data'])));
    }

    public function testARetryWithTheSameKeyAddsOnce(): void
    {
        $this->send($this->owner, 'POST', '/api/v1/firm/bank-accounts', ['account' => self::SECOND_IBAN, 'currency' => 'CZK'], 'account-1');
        self::assertResponseStatusCodeSame(201);
        $first = $this->json()['data'];
        $this->send($this->owner, 'POST', '/api/v1/firm/bank-accounts', ['account' => self::SECOND_IBAN, 'currency' => 'CZK'], 'account-1');

        self::assertResponseStatusCodeSame(201);
        self::assertSame('true', $this->client->getResponse()->headers->get('Idempotent-Replayed'));
        self::assertSame($first, $this->json()['data']);
        self::assertCount(2, $this->em()->getRepository(FirmBankAccount::class)->findAll());
    }

    public function testAnAccountTheFirmHasIsRefusedWithItsId(): void
    {
        $this->get('/api/v1/firm/bank-accounts', secret: $this->owner);
        $existing = $this->at('data', 0, 'id');

        $this->send($this->owner, 'POST', '/api/v1/firm/bank-accounts', ['account' => $this->domesticAccount(), 'currency' => 'EUR']);

        $this->assertProblem(409, 'duplicate', ['existing_id' => $existing]);
        self::assertCount(1, $this->em()->getRepository(FirmBankAccount::class)->findAll());
    }

    /**
     * @param array<string, mixed>  $body
     * @param array<string, string> $problem
     */
    #[DataProvider('invalidAccounts')]
    public function testAnAddNamesTheFieldItRefuses(array $body, array $problem): void
    {
        $this->send($this->owner, 'POST', '/api/v1/firm/bank-accounts', $body);

        $this->assertProblem(400, 'invalid_parameter', $problem);
        self::assertCount(1, $this->em()->getRepository(FirmBankAccount::class)->findAll());
    }

    /**
     * @return iterable<string, array{array<string, mixed>, array<string, string>}>
     */
    public static function invalidAccounts(): iterable
    {
        yield 'not an account' => [['account' => 'CZ0000', 'currency' => 'CZK'], ['parameter' => 'account', 'reason' => 'invalid_iban']];
        yield 'an IBAN that fails its check' => [['account' => 'CZ6508000000192000145398', 'currency' => 'CZK'], ['parameter' => 'account', 'reason' => 'invalid_iban']];
        yield 'an unknown currency' => [['account' => self::SECOND_IBAN, 'currency' => 'XYZ'], ['parameter' => 'currency', 'reason' => 'unknown_currency']];
        yield 'no currency' => [['account' => self::SECOND_IBAN], ['parameter' => 'currency']];
    }

    public function testBeforeTheSetUpThereIsNoFirm(): void
    {
        $this->em()->getConnection()->executeStatement('DELETE FROM firm_bank_account');
        $this->em()->getConnection()->executeStatement('DELETE FROM legal_entity');
        $this->em()->clear();

        $this->send($this->owner, 'POST', '/api/v1/firm/bank-accounts', ['account' => self::IBAN, 'currency' => 'CZK']);
        $this->assertProblem(404, 'not_found');
        $this->get('/api/v1/firm/bank-accounts', secret: $this->owner);
        self::assertResponseStatusCodeSame(404);
    }

    public function testAnUnknownAccountIsNotFound(): void
    {
        $this->get('/api/v1/firm/bank-accounts/0192f1a4-0000-7000-8000-000000000000', secret: $this->owner);
        self::assertResponseStatusCodeSame(404);
        $this->get('/api/v1/firm/bank-accounts/not-an-id', secret: $this->owner);
        self::assertResponseStatusCodeSame(404);
    }

    public function testAMemberIsRefusedWithOwnerOnly(): void
    {
        $member = $this->issued([ApiScope::from('firm_bank_accounts:write')]);
        $this->get('/api/v1/firm/bank-accounts', secret: $this->owner);
        $existing = $this->at('data', 0, 'id');
        self::assertIsString($existing);

        $this->send($member, 'POST', '/api/v1/firm/bank-accounts', ['account' => self::SECOND_IBAN, 'currency' => 'CZK']);
        $this->assertProblem(403, 'owner_only');
        // Refused before its values are read, so it learns nothing of the rules.
        $this->send($member, 'POST', '/api/v1/firm/bank-accounts', ['account' => 'CZ0000', 'currency' => 'XYZ']);
        $this->assertProblem(403, 'owner_only');
        $this->get('/api/v1/firm/bank-accounts', secret: $member);
        $this->assertProblem(403, 'owner_only');
        $this->get('/api/v1/firm/bank-accounts/'.$existing, secret: $member);
        $this->assertProblem(403, 'owner_only');
        self::assertCount(1, $this->em()->getRepository(FirmBankAccount::class)->findAll());
    }

    public function testAGuestIsRefused(): void
    {
        $guestToken = $this->issued([ApiScope::from('firm_bank_accounts:write')]);
        $membership = $this->em()->getRepository(Membership::class)->findOneBy(['user' => $this->user->id()]);
        self::assertInstanceOf(Membership::class, $membership);
        $membership->changeRole(Role::Guest, $this->em()->find(Party::class, $this->customerId));
        $this->em()->flush();

        $this->send($guestToken, 'POST', '/api/v1/firm/bank-accounts', ['account' => self::SECOND_IBAN, 'currency' => 'CZK']);
        self::assertContains($this->client->getResponse()->getStatusCode(), [401, 403]);
        $this->get('/api/v1/firm/bank-accounts', secret: $guestToken);
        self::assertContains($this->client->getResponse()->getStatusCode(), [401, 403]);

        self::assertCount(1, $this->em()->getRepository(FirmBankAccount::class)->findAll());
    }

    public function testATokenWithoutTheScopeIsRefused(): void
    {
        // The firm's own scope does not reach the accounts: they decide where customers pay.
        $firmOwner = $this->flushed(fn (): string => self::getContainer()->get(ManageApiTokens::class)->issueAsOperator($this->ownerId, 'Firm', $this->withInvoices(ApiScope::from('firm:write')))->secret);
        $this->send($firmOwner, 'POST', '/api/v1/firm/bank-accounts', ['account' => self::SECOND_IBAN, 'currency' => 'CZK']);
        $this->assertProblem(403, 'insufficient_scope');
        $this->get('/api/v1/firm/bank-accounts', secret: $firmOwner);
        $this->assertProblem(403, 'insufficient_scope');

        $reader = $this->flushed(fn (): string => self::getContainer()->get(ManageApiTokens::class)->issueAsOperator($this->ownerId, 'Reader', [ApiScope::from('firm_bank_accounts:read')])->secret);
        $this->get('/api/v1/firm/bank-accounts', secret: $reader);
        self::assertResponseIsSuccessful();
        $this->send($reader, 'POST', '/api/v1/firm/bank-accounts', ['account' => self::SECOND_IBAN, 'currency' => 'CZK']);
        $this->assertProblem(403, 'insufficient_scope');

        self::assertCount(1, $this->em()->getRepository(FirmBankAccount::class)->findAll());
    }

    public function testTheAccountsAreNoMcpTools(): void
    {
        $this->mcp($this->owner, 'initialize', ['protocolVersion' => '2025-06-18', 'capabilities' => new \stdClass(), 'clientInfo' => ['name' => 'test', 'version' => '1.0']]);
        $tools = $this->in($this->mcp($this->owner, 'tools/list'), 'result', 'tools');
        self::assertIsArray($tools);
        $names = array_map(fn (mixed $tool): mixed => $this->in($tool, 'name'), $tools);
        if (class_exists(InvoicingBundle::class)) {
            self::assertContains('foresi_create_invoice', $names);
        }
        self::assertNotContains('foresi_add_firm_bank_account', $names);

        $call = $this->mcp($this->owner, 'tools/call', ['name' => 'foresi_add_firm_bank_account', 'arguments' => ['account' => self::SECOND_IBAN, 'currency' => 'CZK']]);
        $result = $call['result'] ?? null;
        self::assertTrue(isset($call['error']) || (\is_array($result) && true === ($result['isError'] ?? false)), 'the tool is unknown');
        self::assertCount(1, $this->em()->getRepository(FirmBankAccount::class)->findAll());
    }

    private function withoutAccounts(): void
    {
        $this->em()->getConnection()->executeStatement('DELETE FROM firm_bank_account');
        $this->em()->clear();
    }

    /**
     * @return list<array<mixed>>
     */
    private function list(mixed $value): array
    {
        self::assertIsArray($value);
        $items = [];
        foreach ($value as $item) {
            self::assertIsArray($item);
            $items[] = $item;
        }

        return $items;
    }

    /**
     * @param array<string, mixed>|null $body
     */
    private function send(string $secret, string $method, string $path, ?array $body = null, ?string $key = null): void
    {
        $server = ['HTTP_AUTHORIZATION' => 'Bearer '.$secret, 'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];
        if (null !== $key) {
            $server['HTTP_IDEMPOTENCY_KEY'] = $key;
        }
        $this->client->request($method, $path, server: $server, content: null === $body ? null : json_encode($body, \JSON_THROW_ON_ERROR));
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return array<mixed>
     */
    private function mcp(string $secret, string $method, array $params = []): array
    {
        $server = ['HTTP_AUTHORIZATION' => 'Bearer '.$secret, 'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json, text/event-stream', 'HTTP_MCP_PROTOCOL_VERSION' => '2025-06-18'];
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

    private function in(mixed $value, string|int ...$path): mixed
    {
        foreach ($path as $key) {
            self::assertIsArray($value);
            self::assertArrayHasKey($key, $value);
            $value = $value[$key];
        }

        return $value;
    }

    /**
     * The scope with the invoices' writes where the invoicing module is installed.
     *
     * @return list<ApiScope>
     */
    private function withInvoices(ApiScope $scope): array
    {
        return class_exists(InvoicingBundle::class) ? [$scope, ApiScope::from('invoices:write')] : [$scope];
    }

    /**
     * The firm's account as a Czech domestic number where the country module, which reads
     * those, is installed; as its IBAN otherwise.
     */
    private function domesticAccount(): string
    {
        return class_exists(CountryBundle::class) ? '19-2000145399/0800' : self::IBAN;
    }
}
