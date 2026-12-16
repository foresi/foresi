<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Contacts\Integration\Tags;

use Foresi\Identity\Domain\ApiScope;
use Foresi\Identity\Infrastructure\Security\SecurityUser;
use Foresi\Shared\Domain\Id;
use Foresi\Tags\Application\Api\CreateTagInput;
use Foresi\Tags\Application\TagWrites;
use Foresi\Tests\Shared\Infrastructure\Api\ApiTestCase;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * The tags of contacts over REST and MCP (spec 36.18): a write gives them by ids or by
 * names, or adds and removes some (D6); every answer carries them; and the search keeps
 * the contacts that carry any of the tags it names.
 */
final class ContactTagsApiTest extends ApiTestCase
{
    private const array PERSON = [
        'kind' => 'person',
        'display_name' => 'Petra Example',
        'street' => 'Example Street 1',
        'city' => 'Example City',
        'postal_code' => '100 00',
        'country_code' => 'CZ',
    ];

    private string $writer;
    private ?string $session = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->writer = $this->issued([ApiScope::from('contacts:write')]);
    }

    public function testAWriteGivesTheTagsByNameOrIdAndTheAnswerCarriesThem(): void
    {
        $vip = $this->tag('VIP', 'pink');

        $this->send('POST', '/api/v1/contacts', self::PERSON + ['tags' => ['vip', 'Partner']]);
        self::assertResponseStatusCodeSame(201);
        $id = $this->at('data', 'id');
        self::assertIsString($id);
        self::assertSame(['Partner', 'VIP'], $this->names('data', 'tags'), 'a name whatever its case; one of no tag creates it');
        self::assertSame(['id' => $vip, 'name' => 'VIP', 'colour' => 'pink'], $this->at('data', 'tags', 1));

        $this->send('POST', '/api/v1/contacts', ['display_name' => 'Jan Example'] + self::PERSON + ['tag_ids' => [$vip]]);
        self::assertResponseStatusCodeSame(201);
        self::assertSame(['VIP'], $this->names('data', 'tags'));

        $this->get('/api/v1/contacts/'.$id);
        self::assertSame(['Partner', 'VIP'], $this->names('data', 'tags'));
        $this->get('/api/v1/contacts/'.$this->customerId);
        self::assertSame([], $this->at('data', 'tags'), 'a contact without tags');
    }

    public function testAnUpdateAddsAndRemovesTagsOrReplacesThem(): void
    {
        $vip = $this->tag('VIP');
        $this->send('POST', '/api/v1/contacts', self::PERSON + ['tag_ids' => [$vip]]);
        $id = $this->at('data', 'id');
        self::assertIsString($id);

        $this->send('PATCH', '/api/v1/contacts/'.$id, ['add_tags' => ['Partner'], 'remove_tags' => ['vip', 'Nothing']]);
        self::assertResponseIsSuccessful();
        self::assertSame(['Partner'], $this->names('data', 'tags'));

        $call = $this->tool('foresi_update_contact', ['contact_id' => $id, 'tags' => ['VIP', 'Late']]);
        self::assertFalse($call['isError'] ?? false);
        $tags = $this->in($call, 'structuredContent', 'data', 'tags');
        self::assertIsArray($tags);
        self::assertSame(['Late', 'VIP'], array_column($tags, 'name'));

        $this->send('PATCH', '/api/v1/contacts/'.$id, ['phone' => '+420 111 111 111']);
        self::assertSame(['Late', 'VIP'], $this->names('data', 'tags'), 'a write that names no tags keeps them');
    }

    public function testTagsGivenTwoWaysAreRefusedAndNothingIsStored(): void
    {
        $vip = $this->tag('VIP');
        $this->send('POST', '/api/v1/contacts', self::PERSON);
        $id = $this->at('data', 'id');
        self::assertIsString($id);

        $this->send('PATCH', '/api/v1/contacts/'.$id, ['phone' => '+420 111 111 111', 'tag_ids' => [$vip], 'add_tags' => ['Partner']]);
        $this->assertProblem(400, 'invalid_parameter');
        self::assertSame(['tags', 'tags_conflict'], [$this->at('parameter'), $this->at('reason')]);

        $this->send('PATCH', '/api/v1/contacts/'.$id, ['tag_ids' => [Id::generate()]]);
        $this->assertProblem(400, 'invalid_parameter');
        self::assertSame(['tag_ids', 'tag_not_found'], [$this->at('parameter'), $this->at('reason')]);

        $this->send('POST', '/api/v1/contacts', ['display_name' => 'Jan Example'] + self::PERSON + ['tags' => ['VIP'], 'tag_ids' => [$vip]]);
        $this->assertProblem(400, 'invalid_parameter');

        $this->get('/api/v1/contacts/'.$id);
        self::assertSame('', $this->at('data', 'phone'), 'the refused write stored nothing');
        self::assertSame([], $this->at('data', 'tags'));
        $this->get('/api/v1/contacts', ['q' => 'Jan Example']);
        self::assertSame([], $this->at('data'), 'nor the refused contact');
    }

    public function testTheSearchKeepsTheContactsWithAnyOfTheTags(): void
    {
        $vip = $this->tag('VIP');
        $this->send('POST', '/api/v1/contacts', self::PERSON + ['tag_ids' => [$vip]]);
        $tagged = $this->at('data', 'id');
        $this->send('POST', '/api/v1/contacts', ['display_name' => 'Jan Example'] + self::PERSON + ['tags' => ['Partner']]);
        $partner = $this->at('data', 'id');

        $this->get('/api/v1/contacts', ['tag' => $vip]);
        self::assertSame([$tagged], $this->ids());
        $this->get('/api/v1/contacts', ['tag' => 'vip']);
        self::assertSame([$tagged], $this->ids(), 'a name whatever its case');
        self::assertSame(['VIP'], $this->names('data', 0, 'tags'));
        $this->get('/api/v1/contacts', ['tag' => 'PARTNER, vip']);
        self::assertSame([$partner, $tagged], $this->ids(), 'any of them, newest first');
        $this->get('/api/v1/contacts', ['tag' => 'Nothing']);
        self::assertSame([], $this->ids(), 'a name of no tag finds none');

        $call = $this->tool('foresi_search_contacts', ['tag' => ['Vip']]);
        self::assertFalse($call['isError'] ?? false);
        $items = $this->in($call, 'structuredContent', 'data', 'items');
        self::assertIsArray($items);
        self::assertSame([$tagged], array_column($items, 'id'));
        $call = $this->tool('foresi_search_contacts', ['tag' => ['partner', $vip]]);
        $items = $this->in($call, 'structuredContent', 'data', 'items');
        self::assertIsArray($items);
        self::assertSame([$partner, $tagged], array_column($items, 'id'), 'ids or names, any of them');
        $call = $this->tool('foresi_search_contacts', ['tag' => ['Nothing']]);
        self::assertSame([], $this->in($call, 'structuredContent', 'data', 'items'));
    }

    public function testTheTagsAreAFieldOfTheFilterOfTheSearch(): void
    {
        $vip = $this->tag('VIP');
        $this->send('POST', '/api/v1/contacts', self::PERSON + ['tag_ids' => [$vip]]);
        $tagged = $this->at('data', 'id');

        $this->get('/api/v1/contacts', ['filter' => json_encode(['conditions' => [['field' => 'tags', 'op' => 'is_any_of', 'value' => [$vip]]]], \JSON_THROW_ON_ERROR)]);
        self::assertResponseIsSuccessful();
        self::assertSame([$tagged], $this->ids());
        $this->get('/api/v1/contacts', ['filter' => json_encode(['conditions' => [['field' => 'tags', 'op' => 'is_empty']]], \JSON_THROW_ON_ERROR)]);
        self::assertSame([$this->customerId], $this->ids());
    }

    private function tag(string $name, string $colour = 'green'): string
    {
        $tokens = self::getContainer()->get(TokenStorageInterface::class);
        $tokens->setToken(new UsernamePasswordToken(SecurityUser::fromUser($this->user), 'main', ['ROLE_USER']));
        try {
            return $this->flushed(static fn (): string => self::getContainer()->get(TagWrites::class)->create(new CreateTagInput($name, $colour))->id());
        } finally {
            $tokens->setToken(null);
        }
    }

    /**
     * @return list<mixed> the names of the tags at the path of the answer
     */
    private function names(string|int ...$keys): array
    {
        $tags = $this->at(...$keys);
        self::assertIsArray($tags);

        return array_column($tags, 'name');
    }

    /**
     * @param array<mixed>|null $body
     */
    private function send(string $method, string $path, ?array $body = null): void
    {
        $this->client->request($method, $path, server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.$this->writer,
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
        ], content: null === $body ? null : json_encode($body, \JSON_THROW_ON_ERROR));
    }

    /**
     * Calls a tool over the MCP endpoint and answers its result.
     *
     * @param array<string, mixed> $arguments
     *
     * @return array<mixed>
     */
    private function tool(string $name, array $arguments): array
    {
        if (null === $this->session) {
            $this->mcp('initialize', ['protocolVersion' => '2025-06-18', 'capabilities' => new \stdClass(), 'clientInfo' => ['name' => 'test', 'version' => '1.0']]);
        }
        $result = $this->in($this->mcp('tools/call', ['name' => $name, 'arguments' => $arguments]), 'result');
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
