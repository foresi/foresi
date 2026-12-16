<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Identity;

use Foresi\Identity\Application\ManageApiTokens;
use Foresi\Identity\Application\Provider\ExternalIdentities;
use Foresi\Identity\Application\Provider\SignInProviders;
use Foresi\Identity\Domain\ApiScope;
use Foresi\Identity\Domain\ExternalIdentity;
use Foresi\Identity\Domain\Role;
use Foresi\Identity\Domain\SignInProvider;
use Foresi\Identity\Domain\SignInProviderKind;
use Foresi\Identity\Domain\User;
use Foresi\Tests\Shared\Infrastructure\Api\ApiTestCase;

/**
 * The sign-in providers on REST and MCP (ADR 0060): the owner lists them and
 * turns one on or off, and is told whom turning it off leaves with "Forgot
 * password" only. A member is refused, and nothing else is offered: a provider
 * is added, changed and removed on the screens.
 */
final class SignInProvidersApiTest extends ApiTestCase
{
    private const string ISSUER = 'https://login.example.com';

    private string $owner;
    private string $memberWriter;
    private SignInProvider $provider;
    private User $pat;
    private ?string $session = null;

    protected function setUp(): void
    {
        parent::setUp();
        $owner = $this->fixtures->user('owner@example.com');
        $this->fixtures->join($owner, Role::Owner);
        $this->owner = $this->flushed(fn (): string => self::getContainer()->get(ManageApiTokens::class)->issueAsOperator($owner->id(), 'People', [ApiScope::from('people:write')])->secret);
        $this->memberWriter = $this->issued([ApiScope::from('people:write')]);
        $this->pat = new User('pat@example.com', null, 'Pat Example');
        $this->em()->persist($this->pat);
        $this->em()->flush();
        $this->fixtures->join($this->pat, Role::Member);
        $this->provider = new SignInProvider('Okta', SignInProviderKind::Oidc, self::ISSUER, self::ISSUER, 'client-1', 'sealed-secret', new \DateTimeImmutable('2026-12-16 09:00:00'));
        self::getContainer()->get(SignInProviders::class)->save($this->provider);
        self::getContainer()->get(ExternalIdentities::class)->save(new ExternalIdentity($this->pat->id(), $this->provider->id(), self::ISSUER, 'subject-pat', null, null, new \DateTimeImmutable('2026-12-16 09:00:00')));
    }

    public function testTheOwnerListsAndTurnsAProviderOffAndOnOverRest(): void
    {
        $listed = ['id' => $this->provider->id(), 'name' => 'Okta', 'kind' => 'oidc', 'issuer' => self::ISSUER, 'enabled' => true, 'trusts_provider_mfa' => false];
        $this->get('/api/v1/sign-in-providers', secret: $this->owner);
        self::assertResponseIsSuccessful();
        self::assertSame(['data' => [$listed]], $this->json());

        $pat = [['id' => $this->pat->id(), 'name' => 'Pat Example', 'email' => 'pat@example.com']];
        $this->send($this->owner, 'POST', '/api/v1/sign-in-providers/'.$this->provider->id().'/disable');
        self::assertResponseIsSuccessful();
        self::assertSame(array_merge($listed, ['enabled' => false, 'affected_people' => $pat]), $this->json()['data']);
        self::assertFalse($this->stored()->isEnabled());

        $this->send($this->owner, 'POST', '/api/v1/sign-in-providers/'.$this->provider->id().'/enable');
        self::assertResponseIsSuccessful();
        self::assertSame($listed + ['affected_people' => $pat], $this->json()['data']);
        self::assertTrue($this->stored()->isEnabled());
    }

    public function testTheOwnerTurnsAProviderOffWithTheToolsAndIsToldWhom(): void
    {
        $listed = $this->tool($this->owner, 'foresi_list_sign_in_providers', []);
        self::assertFalse($listed['isError'] ?? false);
        self::assertSame([$this->provider->id()], array_column((array) $this->in($listed, 'structuredContent', 'data', 'items'), 'id'));

        $off = $this->tool($this->owner, 'foresi_disable_sign_in_provider', ['provider_id' => $this->provider->id()]);
        self::assertFalse($off['isError'] ?? false);
        self::assertSame([['id' => $this->pat->id(), 'name' => 'Pat Example', 'email' => 'pat@example.com']], $this->in($off, 'structuredContent', 'data', 'affected_people'));
        self::assertStringContainsString('Okta is off. 1 people sign in only through it and are left without a way in until they set a first password with "Forgot password" on the sign-in page: Pat Example <pat@example.com>.', $this->text($off));

        $on = $this->tool($this->owner, 'foresi_enable_sign_in_provider', ['provider_id' => $this->provider->id()]);
        self::assertTrue($this->in($on, 'structuredContent', 'data', 'enabled'));
        self::assertStringContainsString('Okta is on. It is the only way in of 1 people: Pat Example <pat@example.com>.', $this->text($on));
    }

    public function testAMemberIsRefusedAndAnUnknownProviderIsNotFound(): void
    {
        $this->get('/api/v1/sign-in-providers', secret: $this->memberWriter);
        self::assertResponseStatusCodeSame(403);
        $this->send($this->memberWriter, 'POST', '/api/v1/sign-in-providers/'.$this->provider->id().'/disable');
        $this->assertProblem(403, 'not_owner');
        self::assertTrue($this->stored()->isEnabled());
        $list = $this->tool($this->memberWriter, 'foresi_list_sign_in_providers', []);
        self::assertTrue($list['isError'] ?? false);

        $this->send($this->owner, 'POST', '/api/v1/sign-in-providers/0193c0de-0000-7000-8000-000000000000/disable');
        $this->assertProblem(404, 'not_found');
    }

    public function testATokenWithoutThePeopleScopeIsRefused(): void
    {
        $this->get('/api/v1/sign-in-providers', secret: $this->secret);
        self::assertResponseStatusCodeSame(403);
        $this->send($this->secret, 'POST', '/api/v1/sign-in-providers/'.$this->provider->id().'/disable');
        $this->assertProblem(403, 'insufficient_scope');
    }

    private function stored(): SignInProvider
    {
        $this->em()->clear();

        return self::getContainer()->get(SignInProviders::class)->get($this->provider->id()) ?? throw new \LogicException('The provider is missing.');
    }

    private function send(string $secret, string $method, string $path): void
    {
        $this->client->request($method, $path, server: ['HTTP_AUTHORIZATION' => 'Bearer '.$secret, 'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], content: '{}');
    }

    /**
     * @param array<string, mixed> $arguments
     *
     * @return array<mixed>
     */
    private function tool(string $secret, string $name, array $arguments): array
    {
        $this->session = null;
        $this->mcp($secret, 'initialize', ['protocolVersion' => '2025-06-18', 'capabilities' => new \stdClass(), 'clientInfo' => ['name' => 'test', 'version' => '1.0']]);
        $result = $this->in($this->mcp($secret, 'tools/call', ['name' => $name, 'arguments' => [] === $arguments ? new \stdClass() : $arguments]), 'result');
        self::assertIsArray($result);

        return $result;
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

    /**
     * @param array<mixed> $call
     */
    private function text(array $call): string
    {
        $text = $this->in($call, 'content', 0, 'text');
        self::assertIsString($text);

        return $text;
    }

    private function in(mixed $value, string|int ...$path): mixed
    {
        foreach ($path as $key) {
            if (!\is_array($value) || !\array_key_exists($key, $value)) {
                return null;
            }
            $value = $value[$key];
        }

        return $value;
    }
}
