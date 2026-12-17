<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Privacy\Infrastructure;

use Foresi\Identity\Application\ManageApiTokens;
use Foresi\Identity\Domain\ApiScope;
use Foresi\Identity\Domain\Role;
use Foresi\Identity\Domain\User;
use Foresi\Party\Domain\Party;
use Foresi\Party\Domain\PartyKind;
use Foresi\Privacy\Application\Export\ExportGeneration;
use Foresi\Privacy\Application\Export\GenerateExport;
use Foresi\Privacy\Infrastructure\Mcp\ListPrivacyRequestsTool;
use Foresi\Tests\Shared\Infrastructure\Api\ApiTestCase;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * The requests over REST and MCP, for owners only: REST records, extends,
 * closes and exports them; MCP only reads them and starts an export.
 */
final class PrivacyApiTest extends ApiTestCase
{
    private User $owner;
    private string $writer;
    private string $jana;
    private ?string $session = null;

    protected function setUp(): void
    {
        parent::setUp();
        Clock::set(new MockClock('2026-12-15 10:00:00', 'UTC'));
        $this->owner = $this->flushed(fn (): User => $this->fixtures->user('owner@example.com'));
        $this->fixtures->join($this->owner, Role::Owner);
        $this->writer = $this->issuedTo($this->owner, [ApiScope::from('privacy:write')]);
        $this->jana = $this->flushed(function (): string {
            $jana = new Party(PartyKind::Person, 'Jana Example', null, null, '');
            $this->em()->persist($jana);

            return $jana->id();
        });
        new Filesystem()->remove($this->exportsDir());
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->exportsDir());
        Clock::set(new NativeClock());
        parent::tearDown();
    }

    public function testAnOwnerRecordsExtendsExportsAndClosesARequestOverRest(): void
    {
        $this->send('POST', '/api/v1/privacy/requests', ['kind' => 'erasure', 'party_id' => $this->jana, 'received_on' => '2027-01-01']);
        $this->assertProblem(400, 'invalid_parameter', ['parameter' => 'received_on']);
        $this->send('POST', '/api/v1/privacy/requests', ['kind' => 'erasure']);
        $this->assertProblem(400, 'invalid_parameter', ['parameter' => 'party_id']);

        $this->send('POST', '/api/v1/privacy/requests', ['kind' => 'erasure', 'party_id' => $this->jana, 'received_on' => '2026-11-30']);
        self::assertResponseStatusCodeSame(201);
        $id = $this->at('data', 'id');
        self::assertIsString($id);
        self::assertSame('/api/v1/privacy/requests/'.$id, $this->client->getResponse()->headers->get('Location'));
        self::assertSame(['erasure', 'open', '2026-11-30', '2026-12-30', false, null], [$this->at('data', 'kind'), $this->at('data', 'state'), $this->at('data', 'received_on'), $this->at('data', 'due_on'), $this->at('data', 'overdue'), $this->at('data', 'extension')]);
        self::assertSame(['party_id' => $this->jana, 'user_id' => null, 'name' => 'Jana Example'], $this->at('data', 'subject'));
        self::assertSame(['user_id' => $this->owner->id(), 'name' => $this->owner->displayName()], $this->at('data', 'handled_by'));
        self::assertSame(['state' => 'none', 'ready_at' => null, 'expires_at' => null, 'download' => null, 'shared_at' => null], $this->at('data', 'export'));
        self::assertFalse($this->at('data', 'filed_by_person'));

        $this->send('POST', '/api/v1/privacy/requests/'.$id.'/extend', ['months' => 3, 'reason' => 'Many records.']);
        $this->assertProblem(400, 'invalid_parameter', ['parameter' => 'months']);
        $this->send('POST', '/api/v1/privacy/requests/'.$id.'/extend', ['months' => 1, 'reason' => 'Many records.']);
        self::assertResponseIsSuccessful();
        self::assertSame(['2027-01-30', ['months' => 1, 'reason' => 'Many records.']], [$this->at('data', 'due_on'), $this->at('data', 'extension')]);

        $this->get('/api/v1/privacy/requests/'.$id.'/export', secret: $this->writer);
        $this->assertProblem(404, 'export_not_ready');
        $this->send('POST', '/api/v1/privacy/requests/'.$id.'/export');
        self::assertResponseStatusCodeSame(202);
        self::assertSame('generating', $this->at('data', 'export', 'state'));
        $this->send('POST', '/api/v1/privacy/requests/'.$id.'/export');
        $this->assertProblem(409, 'export_generating');
        self::getContainer()->get(ExportGeneration::class)->generate(new GenerateExport($id, 'en'));

        $this->get('/api/v1/privacy/requests/'.$id, secret: $this->writer);
        self::assertSame('ready', $this->at('data', 'export', 'state'));
        self::assertSame('2026-12-22T10:00:00+00:00', $this->at('data', 'export', 'expires_at'));
        self::assertSame('/api/v1/privacy/requests/'.$id.'/export', $this->at('data', 'export', 'download'));
        $found = $this->at('data', 'found');
        self::assertIsArray($found);
        self::assertContains(['module' => 'party', 'record' => 'contact', 'count' => 1], $found, 'The sources of the installed modules find her among the contacts.');
        self::assertSame([], array_values(array_filter($found, static fn (mixed $row): bool => \is_array($row) && 'tests' === ($row['module'] ?? null))), 'No letter is about her.');
        $this->get('/api/v1/privacy/requests/'.$id.'/export', secret: $this->writer);
        self::assertResponseIsSuccessful();
        $response = $this->client->getResponse();
        self::assertInstanceOf(BinaryFileResponse::class, $response);
        self::assertSame('application/zip', $response->headers->get('Content-Type'));
        self::assertSame('attachment; filename=personal-data-2026-11-30-'.substr($id, -12).'.zip', $response->headers->get('Content-Disposition'));
        self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));

        $this->send('POST', '/api/v1/privacy/requests/'.$id.'/close', ['note' => 'Erased.']);
        self::assertResponseIsSuccessful();
        self::assertSame(['closed', 'Erased.'], [$this->at('data', 'state'), $this->at('data', 'closing_note')]);
        $this->send('POST', '/api/v1/privacy/requests/'.$id.'/close', []);
        $this->assertProblem(409, 'closed');

        $this->get('/api/v1/privacy/requests', ['state' => 'closed'], $this->writer);
        self::assertSame([$id], array_column($this->rows(), 'id'));
        self::assertArrayNotHasKey('found', $this->rows()[0], 'The list does not ask the sources.');
        $this->get('/api/v1/privacy/requests', ['state' => 'open'], $this->writer);
        self::assertSame([], $this->rows());
        $this->get('/api/v1/privacy/requests', ['state' => 'pending'], $this->writer);
        $this->assertProblem(400, 'invalid_parameter', ['parameter' => 'state']);
        $this->get('/api/v1/privacy/requests/0193a000-0000-7000-8000-0000000000ff', secret: $this->writer);
        $this->assertProblem(404, 'not_found');
    }

    public function testOnlyAnOwnerWithTheScopeHandlesTheRequests(): void
    {
        $this->send('POST', '/api/v1/privacy/requests', ['kind' => 'access', 'party_id' => $this->jana]);
        $id = $this->at('data', 'id');
        self::assertIsString($id);

        $member = $this->issued([ApiScope::from('privacy:write')]);
        $this->get('/api/v1/privacy/requests', [], $member);
        $this->assertProblem(403, 'forbidden');
        $this->send('POST', '/api/v1/privacy/requests', ['kind' => 'access', 'party_id' => $this->jana], $member);
        $this->assertProblem(403, 'forbidden');
        $this->get('/api/v1/privacy/requests/'.$id.'/export', secret: $member);
        $this->assertProblem(403, 'forbidden');

        $reader = $this->issuedTo($this->owner, [ApiScope::from('privacy:read')]);
        $this->get('/api/v1/privacy/requests', [], $reader);
        self::assertResponseIsSuccessful();
        $this->send('POST', '/api/v1/privacy/requests/'.$id.'/export', [], $reader);
        $this->assertProblem(403, 'insufficient_scope');
        $this->get('/api/v1/privacy/requests', [], $this->issuedTo($this->owner, [ApiScope::from('firm:read')]));
        $this->assertProblem(403, 'insufficient_scope');

        self::assertTrue(self::getContainer()->get(ListPrivacyRequestsTool::class)->staffOnly());
    }

    public function testAnOwnerReadsWhatErasingDoesAndErasesOverRestOnly(): void
    {
        $this->send('POST', '/api/v1/privacy/requests', ['kind' => 'access', 'party_id' => $this->jana]);
        $access = $this->at('data', 'id');
        self::assertIsString($access);
        $this->get('/api/v1/privacy/requests/'.$access.'/erasure', secret: $this->writer);
        $this->assertProblem(409, 'not_an_erasure');

        $this->send('POST', '/api/v1/privacy/requests', ['kind' => 'erasure', 'party_id' => $this->jana]);
        $id = $this->at('data', 'id');
        self::assertIsString($id);
        $this->get('/api/v1/privacy/requests/'.$id.'/erasure', secret: $this->writer);
        self::assertResponseIsSuccessful();
        self::assertSame([$id, false, null], [$this->at('data', 'request_id'), $this->at('data', 'done'), $this->at('data', 'erased_at')]);
        self::assertContains('party', array_column($this->modules(), 'module'));
        $this->get('/api/v1/privacy/requests/'.$id, secret: $this->writer);
        self::assertSame(['Jana Example', null], [$this->at('data', 'subject', 'name'), $this->at('data', 'erased_at')], 'Reading the plan changes nothing.');

        $this->client->request('POST', '/api/v1/privacy/requests/'.$id.'/erasure', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$this->writer, 'HTTP_ACCEPT' => 'application/json']);
        $this->assertProblem(400, 'idempotency_key_required');
        $this->send('POST', '/api/v1/privacy/requests/'.$id.'/erasure');
        self::assertResponseIsSuccessful();
        self::assertSame([true, '2026-12-15T10:00:00+00:00'], [$this->at('data', 'done'), $this->at('data', 'erased_at')]);
        self::assertContains('party', array_column($this->modules(), 'module'));
        $this->get('/api/v1/privacy/requests/'.$id, secret: $this->writer);
        self::assertSame(['[erased]', '2026-12-15T10:00:00+00:00', 'open'], [$this->at('data', 'subject', 'name'), $this->at('data', 'erased_at'), $this->at('data', 'state')]);
        $this->send('POST', '/api/v1/privacy/requests/'.$id.'/erasure');
        $this->assertProblem(409, 'already_erased');
    }

    public function testAnOwnerSharesAReviewedExportWithThePersonOverRestOnly(): void
    {
        $person = $this->flushed(fn (): User => $this->fixtures->user('person@example.com'));
        $this->fixtures->join($person, Role::Member);
        $this->send('POST', '/api/v1/privacy/requests', ['kind' => 'access', 'user_id' => $person->id()]);
        $id = $this->at('data', 'id');
        self::assertIsString($id);
        $this->send('POST', '/api/v1/privacy/requests/'.$id.'/export/share');
        $this->assertProblem(409, 'export_not_ready');

        $this->send('POST', '/api/v1/privacy/requests/'.$id.'/export');
        self::getContainer()->get(ExportGeneration::class)->generate(new GenerateExport($id, 'en'));
        $this->send('POST', '/api/v1/privacy/requests/'.$id.'/export/share', [], $this->issued([ApiScope::from('privacy:write')]));
        $this->assertProblem(403, 'forbidden');
        $this->send('POST', '/api/v1/privacy/requests/'.$id.'/export/share');
        self::assertResponseIsSuccessful();
        self::assertSame('2026-12-15T10:00:00+00:00', $this->at('data', 'export', 'shared_at'));

        $this->send('POST', '/api/v1/privacy/requests', ['kind' => 'access', 'party_id' => $this->jana]);
        $contact = $this->at('data', 'id');
        self::assertIsString($contact);
        $this->send('POST', '/api/v1/privacy/requests/'.$contact.'/export');
        self::getContainer()->get(ExportGeneration::class)->generate(new GenerateExport($contact, 'en'));
        $this->send('POST', '/api/v1/privacy/requests/'.$contact.'/export/share');
        $this->assertProblem(409, 'no_user');
    }

    public function testMcpReadsTheRequestsAndStartsAnExportButChangesNothingElse(): void
    {
        $this->send('POST', '/api/v1/privacy/requests', ['kind' => 'portability', 'party_id' => $this->jana]);
        $id = $this->at('data', 'id');
        self::assertIsString($id);

        $listed = $this->in($this->mcp('tools/list'), 'result', 'tools');
        self::assertIsArray($listed);
        $privacy = array_values(array_filter(array_column($listed, 'name'), static fn (mixed $name): bool => \is_string($name) && str_contains($name, 'privacy')));
        sort($privacy);
        self::assertSame(['foresi_export_privacy_request', 'foresi_get_privacy_request', 'foresi_list_privacy_requests'], $privacy);

        $listed = $this->in($this->tool('foresi_list_privacy_requests', ['state' => 'open']), 'structuredContent', 'data', 'items');
        $this->get('/api/v1/privacy/requests', ['state' => 'open'], $this->writer);
        self::assertSame($this->json()['data'], $listed);
        $one = $this->in($this->tool('foresi_get_privacy_request', ['request_id' => $id]), 'structuredContent', 'data');
        $this->get('/api/v1/privacy/requests/'.$id, secret: $this->writer);
        self::assertSame($this->json()['data'], $one);

        $started = $this->tool('foresi_export_privacy_request', ['request_id' => $id, 'idempotency_key' => 'export-jana']);
        self::assertSame('generating', $this->in($started, 'structuredContent', 'data', 'export', 'state'));
        $unknown = $this->in($this->mcp('tools/call', ['name' => 'foresi_get_privacy_request', 'arguments' => ['request_id' => '0193a000-0000-7000-8000-0000000000ff']]), 'result');
        self::assertIsArray($unknown);
        self::assertTrue($unknown['isError'] ?? false);
        self::assertStringContainsString('foresi_list_privacy_requests', json_encode($unknown, \JSON_THROW_ON_ERROR));
    }

    /**
     * @param list<ApiScope> $scopes
     */
    private function issuedTo(User $user, array $scopes): string
    {
        return $this->flushed(static fn (): string => self::getContainer()->get(ManageApiTokens::class)->issueAsOperator($user->id(), 'Privacy', $scopes)->secret);
    }

    private function exportsDir(): string
    {
        return self::getContainer()->getParameter('app.privacy_exports_dir');
    }

    /**
     * @return list<array<mixed>>
     */
    private function modules(): array
    {
        $modules = $this->at('data', 'modules');
        self::assertIsArray($modules);

        return array_values(array_filter($modules, is_array(...)));
    }

    /**
     * @return list<array<mixed>>
     */
    private function rows(): array
    {
        $rows = $this->at('data');
        self::assertIsArray($rows);

        return array_values(array_filter($rows, is_array(...)));
    }

    /**
     * @param array<string, mixed>|null $body
     */
    private function send(string $method, string $path, ?array $body = null, ?string $secret = null): void
    {
        $this->client->request($method, $path, server: ['HTTP_AUTHORIZATION' => 'Bearer '.($secret ?? $this->writer), 'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_IDEMPOTENCY_KEY' => bin2hex(random_bytes(8))], content: null === $body ? null : json_encode($body, \JSON_THROW_ON_ERROR));
    }

    /**
     * @param array<string, mixed> $arguments
     *
     * @return array<mixed>
     */
    private function tool(string $name, array $arguments): array
    {
        $result = $this->in($this->mcp('tools/call', ['name' => $name, 'arguments' => [] === $arguments ? new \stdClass() : $arguments]), 'result');
        self::assertIsArray($result);
        self::assertFalse($result['isError'] ?? false, json_encode($result, \JSON_THROW_ON_ERROR));

        return $result;
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return array<mixed>
     */
    private function mcp(string $method, array $params = []): array
    {
        if (null === $this->session && 'initialize' !== $method) {
            $this->mcp('initialize', ['protocolVersion' => '2025-06-18', 'capabilities' => new \stdClass(), 'clientInfo' => ['name' => 'test', 'version' => '1.0']]);
        }
        $server = ['HTTP_AUTHORIZATION' => 'Bearer '.$this->writer, 'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json, text/event-stream', 'HTTP_MCP_PROTOCOL_VERSION' => '2025-06-18'];
        if (null !== $this->session) {
            $server['HTTP_MCP_SESSION_ID'] = $this->session;
        }
        $this->client->request('POST', '/mcp', server: $server, content: json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => [] === $params ? new \stdClass() : $params], \JSON_THROW_ON_ERROR));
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
