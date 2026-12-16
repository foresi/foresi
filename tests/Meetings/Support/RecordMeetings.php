<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Meetings\Support;

use Foresi\Identity\Application\ManageApiTokens;
use Foresi\Identity\Domain\ApiScope;
use Foresi\Identity\Domain\Membership;
use Foresi\Identity\Domain\Role;
use Foresi\Identity\Domain\User;
use Foresi\Identity\Infrastructure\Security\SecurityUser;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\NativeClock;

/**
 * For the tests of a record's Meetings tab, on an ApiTestCase: the clock at
 * Thursday 26 November 2026, meetings made over MCP, and the person signed in.
 * The writer's token also writes projects, which are set up over MCP; a test of
 * another module's record names the scope that writes it, as a scope is there
 * only with its module.
 */
trait RecordMeetings
{
    private string $writer;
    private ?string $session = null;

    protected function tearDown(): void
    {
        Clock::set(new NativeClock());
        parent::tearDown();
    }

    private function setUpRecordMeetings(ApiScope ...$scopes): void
    {
        Clock::set(new MockClock('2026-11-26 10:00:00', 'UTC'));
        $this->writer = $this->issued([ApiScope::from('meetings:write'), ApiScope::from('projects:write'), ...array_values($scopes)]);
    }

    private function signIn(?User $user = null): void
    {
        $user ??= $this->user;
        $this->client->loginUser(new SecurityUser($user->id(), $user->email(), (string) $user->passwordHash()), 'main');
    }

    /**
     * A person of the firm besides the signed-in one, with a token of their own.
     *
     * @return array{User, string, string} the person, the id of their membership and their token (none for a guest)
     */
    private function colleague(Role $role = Role::Member): array
    {
        $user = $this->fixtures->user('colleague@example.com');
        $this->fixtures->join($user, $role);
        $membership = $this->em()->getRepository(Membership::class)->findOneBy(['user' => $user->id()]);
        self::assertInstanceOf(Membership::class, $membership);
        $secret = Role::Guest === $role ? '' : $this->flushed(fn (): string => self::getContainer()->get(ManageApiTokens::class)->issueAsOperator($user->id(), 'Colleague', [ApiScope::from('meetings:write'), ApiScope::from('projects:write')])->secret);

        return [$user, $membership->id(), $secret];
    }

    /**
     * A one-off meeting about a record.
     *
     * @param list<string>|null $attendees
     */
    private function meeting(string $title, string $heldOn, string $kind, string $id, ?string $secret = null, ?array $attendees = null): string
    {
        $arguments = ['title' => $title, 'held_on' => $heldOn, 'links' => [['kind' => $kind, 'id' => $id]], 'idempotency_key' => 'meeting-'.md5($title)];
        if (null !== $attendees) {
            $arguments['attendee_ids'] = $attendees;
        }

        return $this->id($this->call('foresi_create_meeting', $arguments, $secret));
    }

    /**
     * @param array<string, mixed> $arguments
     *
     * @return array<mixed>
     */
    private function call(string $name, array $arguments, ?string $secret = null): array
    {
        $result = $this->tool($secret ?? $this->writer, $name, $arguments);
        self::assertFalse($result['isError'] ?? false, $name.': '.json_encode($result, \JSON_THROW_ON_ERROR));

        return $result;
    }

    /**
     * @param array<mixed> $result
     */
    private function id(array $result): string
    {
        $id = $this->in($result, 'structuredContent', 'data', 'id');
        self::assertIsString($id);

        return $id;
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
