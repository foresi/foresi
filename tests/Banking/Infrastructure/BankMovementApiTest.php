<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Banking\Infrastructure;

use Foresi\Banking\Application\MovementInput;
use Foresi\Banking\Application\RecordMovement;
use Foresi\Banking\Application\TrustVerdict;
use Foresi\Banking\Contract\MovementDirection;
use Foresi\Banking\Contract\MovementTrust;
use Foresi\Banking\Domain\MovementState;
use Foresi\Banking\Infrastructure\Api\BankMovementListQuery;
use Foresi\Identity\Domain\ApiScope;
use Foresi\Party\Application\FirmBankAccounts;
use Foresi\Party\Domain\FirmBankAccount;
use Foresi\Shared\Domain\Currency;
use Foresi\Shared\Domain\Money;
use Foresi\Tests\Shared\Infrastructure\Api\ApiTestCase;

/**
 * The bank movements over REST and MCP: searching them, marking one as the
 * owner's money or an own transfer and taking the mark back, and the scopes.
 */
final class BankMovementApiTest extends ApiTestCase
{
    private string $writer;
    private ?string $session = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->writer = $this->issued([ApiScope::from('bank:write')]);
    }

    public function testTheStatesOfTheQueryAreThoseOfTheMovement(): void
    {
        self::assertSame(array_column(MovementState::cases(), 'value'), BankMovementListQuery::STATES);
        self::assertSame(array_column(MovementDirection::cases(), 'value'), BankMovementListQuery::DIRECTIONS);
    }

    public function testMovementsAreSearchedNarrowedAndPaged(): void
    {
        $deposit = $this->movement('50000.00', '2026-12-07');
        $second = $this->movement('34501.43', '2026-12-09');
        $out = $this->movement('120.00', '2026-12-10', MovementDirection::Outgoing);

        $this->get('/api/v1/bank/movements', secret: $this->writer);
        self::assertSame([$out, $second, $deposit], $this->ids());
        self::assertSame(['id' => $second, 'direction' => 'incoming', 'amount' => ['amount_minor' => 3450143, 'currency' => 'CZK', 'minor_units' => 2], 'booked_on' => '2026-12-09', 'state' => 'unmatched', 'markable' => true, 'invoices' => []], array_intersect_key($this->at('data', 1), array_flip(['id', 'direction', 'amount', 'booked_on', 'state', 'markable', 'invoices'])));
        $this->get('/api/v1/bank/movements', ['direction' => 'incoming', 'booked_from' => '2026-12-08'], $this->writer);
        self::assertSame([$second], $this->ids());
        $this->get('/api/v1/bank/movements', ['q' => '34501,43'], $this->writer);
        self::assertSame([$second], $this->ids());
        $this->get('/api/v1/bank/movements', ['booked_to' => '2026-12-07', 'state' => 'unmatched'], $this->writer);
        self::assertSame([$deposit], $this->ids());
        self::assertSame([[$out, $second], [$deposit]], $this->pagesAs($this->writer, 2));
        $this->get('/api/v1/bank/movements/'.$deposit, secret: $this->writer);
        self::assertSame($deposit, $this->at('data', 'id'));
        $this->get('/api/v1/bank/movements', ['state' => 'gone'], $this->writer);
        self::assertResponseStatusCodeSame(400);
        $this->get('/api/v1/bank/movements/0198f3a4-0000-7000-8000-000000000001', secret: $this->writer);
        $this->assertProblem(404, 'not_found');

        $call = $this->tool($this->writer, 'foresi_search_bank_movements', ['direction' => 'incoming', 'limit' => 1]);
        self::assertFalse($call['isError'] ?? false);
        self::assertSame($second, $this->in($call, 'structuredContent', 'data', 'items', 0, 'id'));
        self::assertIsString($this->in($call, 'structuredContent', 'data', 'next_cursor'));
    }

    public function testAMovementIsMarkedAndUnmarkedOverRestAndMcp(): void
    {
        $deposit = $this->movement('50000.00', '2026-12-07');
        $withdrawal = $this->movement('2000.00', '2026-12-08', MovementDirection::Outgoing);

        $this->send('PUT', '/api/v1/bank/movements/'.$deposit.'/mark', ['mark' => 'owner_money'], $this->writer);
        self::assertResponseIsSuccessful();
        self::assertSame(['owner_money', null, false], [$this->at('data', 'state'), $this->at('data', 'unmatched_reason'), $this->at('data', 'markable')]);
        $this->send('PUT', '/api/v1/bank/movements/'.$deposit.'/mark', ['mark' => 'own_transfer'], $this->writer);
        $this->assertProblem(409, 'not_markable');
        $this->send('PUT', '/api/v1/bank/movements/'.$deposit.'/mark', ['mark' => 'paired'], $this->writer);
        self::assertResponseStatusCodeSame(400);
        $this->get('/api/v1/bank/movements', ['state' => 'owner_money'], $this->writer);
        self::assertSame([$deposit], $this->ids());

        $this->send('DELETE', '/api/v1/bank/movements/'.$deposit.'/mark', [], $this->writer);
        self::assertResponseIsSuccessful();
        self::assertSame(['unmatched', 'no_symbol'], [$this->at('data', 'state'), $this->at('data', 'unmatched_reason')]);
        $this->send('DELETE', '/api/v1/bank/movements/'.$deposit.'/mark', [], $this->writer);
        $this->assertProblem(409, 'not_marked');

        $call = $this->tool($this->writer, 'foresi_mark_bank_movement', ['movement_id' => $withdrawal, 'mark' => 'owner_money']);
        self::assertFalse($call['isError'] ?? false);
        $this->get('/api/v1/bank/movements/'.$withdrawal, secret: $this->writer);
        self::assertSame('owner_money', $this->at('data', 'state'));
        $call = $this->tool($this->writer, 'foresi_unmark_bank_movement', ['movement_id' => $withdrawal]);
        self::assertFalse($call['isError'] ?? false);
        $this->get('/api/v1/bank/movements/'.$withdrawal, secret: $this->writer);
        self::assertNotSame('owner_money', $this->at('data', 'state'));
    }

    public function testATokenWithoutTheScopeIsRefused(): void
    {
        $movement = $this->movement('100.00', '2026-12-07');

        $this->get('/api/v1/bank/movements', secret: $this->issued([ApiScope::from('payments:read')]));
        $this->assertProblem(403, 'insufficient_scope');
        $this->send('PUT', '/api/v1/bank/movements/'.$movement.'/mark', ['mark' => 'owner_money'], $this->issued([ApiScope::from('bank:read')]));
        $this->assertProblem(403, 'insufficient_scope');
        $this->get('/api/v1/bank/movements/'.$movement, secret: $this->writer);
        self::assertSame('unmatched', $this->at('data', 'state'));
    }

    private function movement(string $amount, string $bookedOn, MovementDirection $direction = MovementDirection::Incoming): string
    {
        return $this->flushed(function () use ($amount, $bookedOn, $direction): string {
            $container = self::getContainer();
            $account = $container->get(FirmBankAccounts::class)->ofIban(self::IBAN);
            self::assertInstanceOf(FirmBankAccount::class, $account);

            return $container->get(RecordMovement::class)->record(new MovementInput(
                $account->id(),
                null,
                $direction,
                Money::of($amount, Currency::of('CZK')),
                new \DateTimeImmutable($bookedOn),
                '123456789/0100',
                null,
                'Example Owner',
                null,
                null,
                null,
                null,
                null,
            ), new TrustVerdict(MovementTrust::Verified, TrustVerdict::DMARC))->id();
        });
    }

    /**
     * @return list<list<string>>
     */
    private function pagesAs(string $secret, int $limit): array
    {
        $pages = [];
        $cursor = null;
        do {
            $this->get('/api/v1/bank/movements', ['limit' => (string) $limit] + (null === $cursor ? [] : ['cursor' => $cursor]), $secret);
            $pages[] = $this->ids();
            $cursor = $this->json()['next_cursor'];
            self::assertTrue(null === $cursor || \is_string($cursor));
        } while (null !== $cursor && \count($pages) < 10);

        return $pages;
    }

    /**
     * @param array<string, mixed> $body
     */
    private function send(string $method, string $path, array $body, string $secret): void
    {
        $this->client->request($method, $path, server: ['HTTP_AUTHORIZATION' => 'Bearer '.$secret, 'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], content: [] === $body ? '' : json_encode($body, \JSON_THROW_ON_ERROR));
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
