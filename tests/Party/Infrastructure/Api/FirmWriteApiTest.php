<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Party\Infrastructure\Api;

use Foresi\Audit\Domain\ActorKind;
use Foresi\Audit\Domain\AuditEntry;
use Foresi\Contacts\ContactsBundle;
use Foresi\Country\CountryBundle;
use Foresi\Identity\Application\ManageApiTokens;
use Foresi\Identity\Domain\ApiScope;
use Foresi\Identity\Domain\Membership;
use Foresi\Identity\Domain\Role;
use Foresi\Invoicing\InvoicingBundle;
use Foresi\Party\Domain\LegalEntity;
use Foresi\Party\Domain\Party;
use Foresi\Tests\Shared\Infrastructure\Api\ApiTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The firm set up and changed over REST by the owner with firm:write, as the
 * firm settings page does it; never an MCP tool.
 */
final class FirmWriteApiTest extends ApiTestCase
{
    private const array SETUP = [
        'name' => 'Example Studio s.r.o.',
        'registration_country' => 'cz',
        'registration_number' => '27082440',
        'vat_status' => 'registered',
        'vat_period_length' => 'quarter',
        'vat_id' => 'CZ27082440',
        'street' => 'Example Street 5',
        'city' => 'Example City',
        'postal_code' => '110 00',
        'country_code' => 'CZ',
        'register_entry' => 'Example register, entry C 5',
    ];

    private string $owner;
    private string $ownerId;
    private ?string $session = null;

    protected function setUp(): void
    {
        parent::setUp();
        $owner = $this->fixtures->user('owner@example.com');
        $this->fixtures->join($owner, Role::Owner);
        $this->ownerId = $owner->id();
        $this->owner = $this->flushed(fn (): string => self::getContainer()->get(ManageApiTokens::class)->issueAsOperator($owner->id(), 'Setup', class_exists(InvoicingBundle::class) ? [ApiScope::from('firm:write'), ApiScope::from('invoices:write')] : [ApiScope::from('firm:write')])->secret);
    }

    public function testTheOwnerSetsUpTheFirmOfAnEmptyInstanceAndItIssues(): void
    {
        $this->withoutFirm();

        $this->send($this->owner, 'POST', '/api/v1/firm', self::SETUP);

        self::assertResponseStatusCodeSame(201);
        self::assertSame('/api/v1/firm', $this->client->getResponse()->headers->get('Location'));
        $created = $this->json()['data'];
        self::assertIsArray($created);
        self::assertSame(['Example Studio s.r.o.', 'CZ', '27082440', 'CZ27082440', 'registered', 'Example register, entry C 5'], [$created['name'], $created['registration_country'], $created['registration_number'], $created['vat_id'], $created['vat_status'], $created['register_entry']]);
        self::assertSame(['street' => 'Example Street 5', 'city' => 'Example City', 'postal_code' => '110 00', 'country_code' => 'CZ'], $created['address']);
        self::assertSame([['registered', 'quarter', null]], array_map(static fn (array $status): array => [$status['status'], $status['period_length'], $status['valid_from']], $this->list($created['vat_statuses'])));

        $this->get('/api/v1/firm', secret: $this->owner);
        self::assertSame($created, $this->json()['data']);

        $entries = $this->em()->getRepository(AuditEntry::class)->findBy(['entityClass' => LegalEntity::class, 'entityId' => $created['id']]);
        self::assertCount(1, $entries);
        self::assertSame([ActorKind::ApiToken, $this->ownerId], [$entries[0]->actorKind(), $entries[0]->userId()]);

        if (!class_exists(InvoicingBundle::class)) {
            self::markTestSkipped('The invoicing module, which issues on the firm, is not installed.');
        }
        $today = new \DateTimeImmutable('today')->format('Y-m-d');
        $this->send($this->owner, 'POST', '/api/v1/invoices', ['customer_id' => $this->customerId, 'issue_date' => $today, 'lines' => [['text' => 'Design', 'unit_price' => '1000.00', 'unit' => 'h']]]);
        self::assertResponseStatusCodeSame(201, (string) $this->client->getResponse()->getContent());
    }

    public function testASecondSetUpIsRefusedWithFirmExists(): void
    {
        $this->send($this->owner, 'POST', '/api/v1/firm', self::SETUP);

        $this->assertProblem(409, 'firm_exists');
        self::assertCount(1, $this->em()->getRepository(LegalEntity::class)->findAll());
    }

    public function testARetryWithTheSameKeyAnswersTheSetUpOnce(): void
    {
        $this->withoutFirm();

        $this->send($this->owner, 'POST', '/api/v1/firm', self::SETUP, 'setup-1');
        self::assertResponseStatusCodeSame(201);
        $first = $this->json()['data'];
        $this->send($this->owner, 'POST', '/api/v1/firm', self::SETUP, 'setup-1');

        self::assertResponseStatusCodeSame(201);
        self::assertSame('true', $this->client->getResponse()->headers->get('Idempotent-Replayed'));
        self::assertSame($first, $this->json()['data']);
        self::assertCount(1, $this->em()->getRepository(LegalEntity::class)->findAll());
    }

    /**
     * @param array<string, mixed>  $change
     * @param array<string, string> $problem
     */
    #[DataProvider('invalidSetUps')]
    public function testASetUpNamesTheFieldItRefuses(array $change, array $problem): void
    {
        if ('registration_number_invalid' === $problem['reason'] && !class_exists(CountryBundle::class)) {
            self::markTestSkipped('The check of a Czech registration number is the country module\'s, which is not installed.');
        }
        $this->withoutFirm();

        $this->send($this->owner, 'POST', '/api/v1/firm', $change + self::SETUP);

        $this->assertProblem(400, 'invalid_parameter', $problem);
        self::assertSame([], $this->em()->getRepository(LegalEntity::class)->findAll());
    }

    /**
     * @return iterable<string, array{array<string, mixed>, array<string, string>}>
     */
    public static function invalidSetUps(): iterable
    {
        yield 'no VAT ID of a payer' => [['vat_id' => null], ['parameter' => 'vat_id', 'reason' => 'vat_id_required']];
        yield 'a VAT ID that is not one' => [['vat_id' => '12345678'], ['parameter' => 'vat_id', 'reason' => 'vat_id_invalid']];
        yield 'an unsupported country' => [['registration_country' => 'XX'], ['parameter' => 'registration_country', 'reason' => 'country_unsupported']];
        yield 'an unsupported country of the address' => [['country_code' => 'XX'], ['parameter' => 'country_code', 'reason' => 'country_unsupported']];
        yield 'a registration number that fails its check' => [['registration_number' => '12345678'], ['parameter' => 'registration_number', 'reason' => 'registration_number_invalid']];
        yield 'a period length of a non-payer' => [['vat_status' => 'not_registered', 'vat_id' => null], ['parameter' => 'vat_period_length', 'reason' => 'period_length_not_allowed']];
        yield 'a day that is not one' => [['vat_valid_from' => '12.11.2026'], ['parameter' => 'vat_valid_from', 'reason' => 'date_invalid']];
        yield 'an empty name' => [['name' => '  '], ['parameter' => 'name', 'reason' => 'required']];
    }

    public function testTheOwnerChangesTheFirmAndKeepsWhatIsNotSent(): void
    {
        $this->send($this->owner, 'PATCH', '/api/v1/firm', ['name' => 'Example Firm a.s.', 'register_entry' => 'Example register, entry B 7', 'city' => 'Example Town']);

        self::assertResponseIsSuccessful();
        $data = $this->json()['data'];
        self::assertIsArray($data);
        self::assertSame([$this->firmId, 'Example Firm a.s.', '12345695', 'CZ12345695', 'registered', 'Example register, entry B 7'], [$data['id'], $data['name'], $data['registration_number'], $data['vat_id'], $data['vat_status'], $data['register_entry']]);
        self::assertSame(['street' => 'Example Street 1', 'city' => 'Example Town', 'postal_code' => '100 00', 'country_code' => 'CZ'], $data['address']);
    }

    public function testAChangeRefusesWhatTheFirmMustKeep(): void
    {
        $this->send($this->owner, 'PATCH', '/api/v1/firm', ['vat_id' => null]);
        $this->assertProblem(409, 'vat_id_missing');

        $this->send($this->owner, 'PATCH', '/api/v1/firm', ['vat_status' => 'not_registered']);
        $this->assertProblem(400, 'invalid_parameter', ['parameter' => 'vat_status']);

        $this->send($this->owner, 'PATCH', '/api/v1/firm', ['street' => '']);
        $this->assertProblem(400, 'invalid_parameter', ['parameter' => 'street', 'reason' => 'required']);

        $this->get('/api/v1/firm', secret: $this->owner);
        self::assertSame(['CZ12345695', 'Example Street 1'], [$this->at('data', 'vat_id'), $this->at('data', 'address', 'street')]);
    }

    public function testAChangeBeforeTheSetUpFindsNoFirm(): void
    {
        $this->withoutFirm();

        $this->send($this->owner, 'PATCH', '/api/v1/firm', ['name' => 'Example Firm a.s.']);

        $this->assertProblem(404, 'not_found');
    }

    public function testAMemberIsRefusedWithOwnerOnly(): void
    {
        $member = $this->issued([ApiScope::from('firm:write')]);

        $this->send($member, 'PATCH', '/api/v1/firm', ['name' => 'Example Firm a.s.']);
        $this->assertProblem(403, 'owner_only');
        $this->withoutFirm();
        $this->send($member, 'POST', '/api/v1/firm', self::SETUP);
        $this->assertProblem(403, 'owner_only');
        // Refused before its values are read, so it learns nothing of the rules.
        $this->send($member, 'POST', '/api/v1/firm', ['name' => ''] + self::SETUP);
        $this->assertProblem(403, 'owner_only');
        self::assertSame([], $this->em()->getRepository(LegalEntity::class)->findAll());
    }

    public function testTheSetUpTrimsWhatItIsSent(): void
    {
        $this->withoutFirm();
        $padded = array_map(static fn (string $value): string => ' '.$value.' ', self::SETUP);

        $this->send($this->owner, 'POST', '/api/v1/firm', ['vat_valid_from' => ' 2026-01-01 ', 'registration_country' => 'cz', 'country_code' => 'cz', 'vat_status' => 'registered', 'vat_period_length' => 'quarter'] + $padded);

        self::assertResponseStatusCodeSame(201, (string) $this->client->getResponse()->getContent());
        $created = $this->json()['data'];
        self::assertIsArray($created);
        self::assertSame(['Example Studio s.r.o.', 'CZ', '27082440', 'CZ27082440', 'registered', 'Example register, entry C 5'], [$created['name'], $created['registration_country'], $created['registration_number'], $created['vat_id'], $created['vat_status'], $created['register_entry']]);
        self::assertSame(['street' => 'Example Street 5', 'city' => 'Example City', 'postal_code' => '110 00', 'country_code' => 'CZ'], $created['address']);
        self::assertSame([['registered', 'quarter', '2026-01-01']], array_map(static fn (array $status): array => [$status['status'], $status['period_length'], $status['valid_from']], $this->list($created['vat_statuses'])));
    }

    public function testAChangeTrimsWhatItIsSent(): void
    {
        $this->send($this->owner, 'PATCH', '/api/v1/firm', ['city' => ' Example Town ', 'registration_country' => 'cz', 'country_code' => 'cz']);

        self::assertResponseIsSuccessful();
        $data = $this->json()['data'];
        self::assertIsArray($data);
        self::assertSame('CZ', $data['registration_country']);
        self::assertSame(['street' => 'Example Street 1', 'city' => 'Example Town', 'postal_code' => '100 00', 'country_code' => 'CZ'], $data['address']);
    }

    public function testAGuestIsRefused(): void
    {
        $guestToken = $this->issued([ApiScope::from('firm:write')]);
        $membership = $this->em()->getRepository(Membership::class)->findOneBy(['user' => $this->user->id()]);
        self::assertInstanceOf(Membership::class, $membership);
        $membership->changeRole(Role::Guest, $this->em()->find(Party::class, $this->customerId));
        $this->em()->flush();

        $this->send($guestToken, 'PATCH', '/api/v1/firm', ['name' => 'Example Firm a.s.']);

        self::assertContains($this->client->getResponse()->getStatusCode(), [401, 403]);
        $this->em()->clear();
        self::assertSame('Example Firm s.r.o.', $this->em()->find(LegalEntity::class, $this->firmId)?->name());
    }

    public function testATokenWithoutTheScopeIsRefused(): void
    {
        $this->send($this->secret, 'PATCH', '/api/v1/firm', ['name' => 'Example Firm a.s.']);
        $this->assertProblem(403, 'insufficient_scope');

        if (!class_exists(ContactsBundle::class)) {
            return;
        }
        $this->send($this->issued([ApiScope::from('contacts:write')]), 'PATCH', '/api/v1/firm', ['name' => 'Example Firm a.s.']);
        $this->assertProblem(403, 'insufficient_scope');
    }

    public function testTheWritesAreNoMcpTools(): void
    {
        $this->mcp($this->owner, 'initialize', ['protocolVersion' => '2025-06-18', 'capabilities' => new \stdClass(), 'clientInfo' => ['name' => 'test', 'version' => '1.0']]);
        $tools = $this->in($this->mcp($this->owner, 'tools/list'), 'result', 'tools');
        self::assertIsArray($tools);
        $names = array_map(fn (mixed $tool): mixed => $this->in($tool, 'name'), $tools);
        self::assertContains('foresi_add_firm_vat_status', $names);
        self::assertNotContains('foresi_create_firm', $names);
        self::assertNotContains('foresi_update_firm', $names);

        $call = $this->mcp($this->owner, 'tools/call', ['name' => 'foresi_update_firm', 'arguments' => ['name' => 'Example Firm a.s.']]);
        $result = $call['result'] ?? null;
        self::assertTrue(isset($call['error']) || (\is_array($result) && true === ($result['isError'] ?? false)), 'the tool is unknown');
        $this->em()->clear();
        self::assertSame('Example Firm s.r.o.', $this->em()->find(LegalEntity::class, $this->firmId)?->name());
    }

    private function withoutFirm(): void
    {
        $this->em()->getConnection()->executeStatement('DELETE FROM legal_entity');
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
}
