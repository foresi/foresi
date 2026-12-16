<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Identity;

use Foresi\Identity\Application\ManageApiTokens;
use Foresi\Identity\Application\UserRepository;
use Foresi\Identity\Domain\ApiScope;
use Foresi\Identity\Domain\Invitation;
use Foresi\Identity\Domain\InvitationToken;
use Foresi\Identity\Domain\Role;
use Foresi\Identity\Infrastructure\Mail\SystemInvitationMailer;
use Foresi\Shared\Application\SystemMail;
use Foresi\Shared\Application\SystemMailer;
use Foresi\Shared\Application\SystemMailUnavailable;
use Foresi\Shared\Infrastructure\Http\ScreenUrls;
use Foresi\Tests\Shared\Infrastructure\Api\ApiTestCase;
use Foresi\Tests\Shared\Infrastructure\Mail\RecordingSystemMailer;
use Foresi\Ui\UiBundle;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Routing\Generator\UrlGenerator;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The invitations on REST and MCP: the owner with people:write invites, lists,
 * sends again and revokes, through the same InvitePeople and the same mail as
 * the People settings page; a member is refused with owner_only.
 */
final class InvitationsApiTest extends ApiTestCase
{
    private string $owner;
    private string $memberWriter;
    private ?string $session = null;

    protected function setUp(): void
    {
        parent::setUp();
        Clock::set(new MockClock('2026-12-03 10:00:00', 'UTC'));
        $owner = $this->fixtures->user('owner@example.com');
        $this->fixtures->join($owner, Role::Owner);
        $this->owner = $this->flushed(fn (): string => self::getContainer()->get(ManageApiTokens::class)->issueAsOperator($owner->id(), 'People', [ApiScope::from('people:write')])->secret);
        $this->memberWriter = $this->issued([ApiScope::from('people:write')]);
        $this->mails();
    }

    protected function tearDown(): void
    {
        Clock::set(new NativeClock());
        parent::tearDown();
    }

    public function testTheOwnerInvitesAPersonWhoIsMailedTheLink(): void
    {
        $this->needsTheAcceptPage();
        $this->send($this->owner, 'POST', '/api/v1/invitations', ['email' => ' Jane@Example.com ', 'name' => 'Jane Example', 'role' => 'guest', 'language' => 'cs']);

        self::assertResponseStatusCodeSame(201);
        $id = $this->at('data', 'id');
        self::assertIsString($id);
        self::assertSame([
            'id' => $id, 'email' => 'jane@example.com', 'name' => 'Jane Example', 'role' => 'guest', 'contact_id' => null, 'language' => 'cs', 'state' => 'pending',
            'created_at' => '2026-12-03T10:00:00+00:00', 'expires_at' => '2026-12-10T10:00:00+00:00', 'mailed' => true, 'link' => null,
        ], $this->json()['data']);
        $mails = $this->mails();
        self::assertCount(1, $mails);
        self::assertSame('jane@example.com', $mails[0]->to);
        self::assertSame('cs', $mails[0]->locale);
        self::assertSame(1, preg_match('#/invitation/([A-Za-z0-9_-]{43})#', $mails[0]->text, $match));
        self::assertSame(InvitationToken::hash($match[1]), $this->invitation($id)->tokenHash());

        $this->get('/api/v1/invitations', secret: $this->owner);
        self::assertResponseIsSuccessful();
        $data = $this->at('data');
        self::assertIsArray($data);
        self::assertSame([$id], array_column($data, 'id'));
    }

    public function testTheOwnerInvitesListsResendsAndRevokesWithTheTools(): void
    {
        $this->needsTheAcceptPage();
        $invited = $this->tool($this->owner, 'foresi_invite_person', ['email' => 'jane@example.com', 'name' => 'Jane Example', 'idempotency_key' => 'invite-jane']);
        self::assertFalse($invited['isError'] ?? false);
        self::assertSame(['member', 'en', true, null], [$this->in($invited, 'structuredContent', 'data', 'role'), $this->in($invited, 'structuredContent', 'data', 'language'), $this->in($invited, 'structuredContent', 'data', 'mailed'), $this->in($invited, 'structuredContent', 'data', 'link')]);
        self::assertStringContainsString('Invited Jane Example <jane@example.com> as a member; the invitation is e-mailed and works for 7 days.', $this->text($invited));
        $id = $this->in($invited, 'structuredContent', 'data', 'id');
        self::assertIsString($id);
        self::assertCount(1, $this->mails());

        // The same key again does not invite twice.
        $again = $this->tool($this->owner, 'foresi_invite_person', ['email' => 'jane@example.com', 'name' => 'Jane Example', 'idempotency_key' => 'invite-jane']);
        self::assertSame($id, $this->in($again, 'structuredContent', 'data', 'id'));
        self::assertSame([], $this->mails());

        $listed = $this->tool($this->owner, 'foresi_list_invitations', []);
        self::assertFalse($listed['isError'] ?? false);
        self::assertSame([$id], array_column((array) $this->in($listed, 'structuredContent', 'data', 'items'), 'id'));

        $oldHash = $this->invitation($id)->tokenHash();
        Clock::set(new MockClock('2026-12-05 10:00:00', 'UTC'));
        $resent = $this->tool($this->owner, 'foresi_resend_invitation', ['invitation_id' => $id]);
        self::assertFalse($resent['isError'] ?? false);
        self::assertSame('2026-12-12T10:00:00+00:00', $this->in($resent, 'structuredContent', 'data', 'expires_at'));
        self::assertCount(1, $this->mails());
        self::assertNotSame($oldHash, $this->invitation($id)->tokenHash());

        $revoked = $this->tool($this->owner, 'foresi_revoke_invitation', ['invitation_id' => $id]);
        self::assertFalse($revoked['isError'] ?? false);
        self::assertSame('revoked', $this->in($revoked, 'structuredContent', 'data', 'state'));
        self::assertSame([], $this->in($this->tool($this->owner, 'foresi_list_invitations', []), 'structuredContent', 'data', 'items'));

        $resentRevoked = $this->tool($this->owner, 'foresi_resend_invitation', ['invitation_id' => $id]);
        self::assertTrue($resentRevoked['isError'] ?? false);
        self::assertSame('not_pending', $this->in($resentRevoked, 'structuredContent', 'error', 'code'));
    }

    public function testWithoutSystemMailTheOwnerGetsTheLinkOnce(): void
    {
        $this->needsTheAcceptPage();
        self::getContainer()->set(SystemMailer::class, new RecordingSystemMailer(new SystemMailUnavailable()));

        $this->send($this->owner, 'POST', '/api/v1/invitations', ['email' => 'jane@example.com', 'name' => 'Jane Example']);

        self::assertResponseStatusCodeSame(201);
        self::assertFalse($this->at('data', 'mailed'));
        $link = $this->at('data', 'link');
        self::assertIsString($link);
        self::assertMatchesRegularExpression('#^http://localhost/invitation/[A-Za-z0-9_-]{43}$#', $link);
        $id = $this->at('data', 'id');
        self::assertIsString($id);
        self::assertSame(InvitationToken::hash(basename($link)), $this->invitation($id)->tokenHash());

        $this->get('/api/v1/invitations', secret: $this->owner);
        $listed = $this->at('data', 0);
        self::assertIsArray($listed);
        self::assertArrayNotHasKey('link', $listed);
    }

    public function testRefusalsNameTheirReasonAndField(): void
    {
        $this->send($this->owner, 'POST', '/api/v1/invitations', ['email' => 'not-an-address', 'name' => 'Jane Example']);
        $this->assertProblem(400, 'invalid_parameter', ['parameter' => 'email', 'reason' => 'email']);
        $this->send($this->owner, 'POST', '/api/v1/invitations', ['email' => 'jane@example.com', 'name' => ' ']);
        $this->assertProblem(400, 'invalid_parameter', ['parameter' => 'name', 'reason' => 'name']);
        $this->send($this->owner, 'POST', '/api/v1/invitations', ['email' => 'jane@example.com', 'name' => 'Jane Example', 'role' => 'owner']);
        self::assertResponseStatusCodeSame(400);
        $this->send($this->owner, 'POST', '/api/v1/invitations', ['email' => 'jane@example.com', 'name' => 'Jane Example', 'contact_id' => '0193c0de-0000-7000-8000-000000000000']);
        $this->assertProblem(400, 'invalid_parameter', ['parameter' => 'contact_id', 'reason' => 'contact']);
        $this->send($this->owner, 'POST', '/api/v1/invitations', ['email' => $this->user->email(), 'name' => 'Already Here']);
        $this->assertProblem(409, 'member');
        $this->send($this->owner, 'POST', '/api/v1/invitations/0193c0de-0000-7000-8000-000000000000/resend');
        $this->assertProblem(404, 'not_found');
        $this->send($this->owner, 'DELETE', '/api/v1/invitations/0193c0de-0000-7000-8000-000000000000');
        $this->assertProblem(404, 'not_found');
        self::assertSame([], $this->mails());
    }

    public function testWithoutThePageThatAcceptsNothingIsInvitedOrSentAgain(): void
    {
        $container = self::getContainer();
        $owner = $container->get(UserRepository::class)->findByEmail('owner@example.com');
        self::assertNotNull($owner);
        $invitation = new Invitation('jane@example.com', 'Jane Example', Role::Member, null, $owner->id(), 'en', InvitationToken::hash(InvitationToken::generate()), new \DateTimeImmutable('2026-12-03 09:00:00'));
        $id = $this->flushed(function () use ($invitation): string {
            $this->em()->persist($invitation);

            return $invitation->id();
        });
        $routes = new UrlGenerator(new RouteCollection(), new RequestContext());
        $container->set(SystemInvitationMailer::class, new SystemInvitationMailer($container->get(SystemMailer::class), $container->get(TranslatorInterface::class), $routes, new ScreenUrls($routes), 'Foresi'));

        $this->send($this->owner, 'POST', '/api/v1/invitations', ['email' => 'john@example.com', 'name' => 'John Example']);
        $this->assertProblem(409, 'no_accept_page', ['detail' => 'This installation runs without its screens, so nobody can accept an invitation on it. Its operator adds the person on the command line (bin/console app:user:create) and gives them an API token (app:api-token:issue).']);
        $this->send($this->owner, 'POST', '/api/v1/invitations/'.$id.'/resend');
        $this->assertProblem(409, 'no_accept_page');

        self::assertSame([], $this->mails());
        $this->get('/api/v1/invitations', secret: $this->owner);
        $data = $this->at('data');
        self::assertIsArray($data);
        self::assertSame([$id], array_column($data, 'id'));
    }

    public function testTheOwnerLinksThePersonToTheirContact(): void
    {
        $this->needsTheAcceptPage();
        $this->send($this->owner, 'POST', '/api/v1/invitations', ['email' => 'jane@example.com', 'name' => 'Jane Example', 'role' => 'guest', 'contact_id' => $this->customerId]);

        self::assertResponseStatusCodeSame(201);
        self::assertSame($this->customerId, $this->at('data', 'contact_id'));
    }

    public function testTheInvitationTakesTheOwnersLanguageOrTheDefaultOne(): void
    {
        $this->needsTheAcceptPage();
        $owner = $this->em()->getRepository(\Foresi\Identity\Domain\User::class)->findOneBy(['email' => 'owner@example.com']);
        self::assertInstanceOf(\Foresi\Identity\Domain\User::class, $owner);
        foreach (['cs', 'en'] as $language) {
            $owner->changeLocale($language);
            $this->em()->flush();
            $this->send($this->owner, 'POST', '/api/v1/invitations', ['email' => $language.'@example.com', 'name' => 'Jane Example']);
            self::assertSame($language, $this->at('data', 'language'));
        }

        // A language the instance no longer offers gives way to its default.
        $owner->changeLocale('zz');
        $this->em()->flush();
        $this->send($this->owner, 'POST', '/api/v1/invitations', ['email' => 'sam@example.com', 'name' => 'Sam Example']);
        self::assertResponseStatusCodeSame(201);
        self::assertSame('en', $this->at('data', 'language'));
    }

    public function testAMemberIsRefusedWithOwnerOnly(): void
    {
        $this->send($this->memberWriter, 'POST', '/api/v1/invitations', ['email' => 'jane@example.com', 'name' => 'Jane Example']);
        $this->assertProblem(403, 'owner_only');
        $this->get('/api/v1/invitations', secret: $this->memberWriter);
        self::assertResponseStatusCodeSame(403);

        $invite = $this->tool($this->memberWriter, 'foresi_invite_person', ['email' => 'jane@example.com', 'name' => 'Jane Example']);
        self::assertTrue($invite['isError'] ?? false);
        self::assertSame('owner_only', $this->in($invite, 'structuredContent', 'error', 'code'));
        $list = $this->tool($this->memberWriter, 'foresi_list_invitations', []);
        self::assertTrue($list['isError'] ?? false);
        foreach (['foresi_resend_invitation', 'foresi_revoke_invitation'] as $tool) {
            $refused = $this->tool($this->memberWriter, $tool, ['invitation_id' => '0193c0de-0000-7000-8000-000000000000']);
            self::assertSame('owner_only', $this->in($refused, 'structuredContent', 'error', 'code'), $tool);
        }
        self::assertSame([], $this->mails());
    }

    public function testATokenWithoutThePeopleScopeIsRefused(): void
    {
        $this->send($this->secret, 'POST', '/api/v1/invitations', ['email' => 'jane@example.com', 'name' => 'Jane Example']);
        $this->assertProblem(403, 'insufficient_scope');
        $this->get('/api/v1/invitations', secret: $this->secret);
        self::assertResponseStatusCodeSame(403);
    }

    private function invitation(string $id): Invitation
    {
        $this->em()->clear();
        $invitation = $this->em()->find(Invitation::class, $id);
        self::assertInstanceOf(Invitation::class, $invitation);

        return $invitation;
    }

    /**
     * The mails sent since the last call; the transport is reset after each read.
     *
     * @return list<SystemMail>
     */
    private function mails(): array
    {
        $transport = self::getContainer()->get('messenger.transport.mail');
        self::assertInstanceOf(InMemoryTransport::class, $transport);
        $mails = [];
        foreach ($transport->getSent() as $envelope) {
            if ($envelope->getMessage() instanceof SystemMail) {
                $mails[] = $envelope->getMessage();
            }
        }
        $transport->reset();

        return $mails;
    }

    /**
     * @param array<string, mixed>|null $body
     */
    private function send(string $secret, string $method, string $path, ?array $body = null): void
    {
        $this->client->request($method, $path, server: ['HTTP_AUTHORIZATION' => 'Bearer '.$secret, 'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], content: null === $body ? null : json_encode($body, \JSON_THROW_ON_ERROR));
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

    /**
     * The link of an invitation opens the page where it is accepted, which the Ui brings.
     * Without the Ui an invitation has no link, so what it issues cannot be tested.
     */
    private function needsTheAcceptPage(): void
    {
        if (!class_exists(UiBundle::class)) {
            self::markTestSkipped('The page that accepts an invitation is the ui module\'s, which is not installed.');
        }
    }
}
