<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Moneta\Infrastructure;

use Foresi\Banking\Contract\MovementDirection;
use Foresi\Moneta\Application\ConnectMoneta;
use Foresi\Moneta\Application\MonetaFailure;
use Foresi\Moneta\Application\SyncMonetaAccounts;
use Foresi\Moneta\Infrastructure\Http\HttpMonetaClient;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\ResponseInterface;

final class HttpMonetaClientTest extends TestCase
{
    private const string TOKEN = 'secret-token-value-123';
    private const string FIXTURES = __DIR__.'/../Fixtures/';

    /** @var list<array{method: string, url: string, options: array<mixed>}> */
    private array $sent = [];

    public function testOnlyGetIsEverSent(): void
    {
        $client = $this->client([
            $this->fixture('introspect.json'),
            $this->fixture('accounts.json'),
            $this->fixture('balance.json'),
            $this->fixture('transactions-pending.json'),
        ]);

        $client->expiry(self::TOKEN);
        $client->accounts(self::TOKEN);
        $client->balance(self::TOKEN, '0012345679');
        $client->bookedEntries(self::TOKEN, '0012345679', new \DateTimeImmutable('2026-12-01'), new \DateTimeImmutable('2026-12-07'));

        self::assertCount(4, $this->sent);
        foreach ($this->sent as $request) {
            self::assertSame('GET', $request['method']);
        }
        self::assertSame('https://api.moneta.cz/api/v1/vip/token/introspect', $this->sent[0]['url']);
        self::assertSame('https://api.moneta.cz/api/v4/vip/aisp/my/accounts?page=0&size=100', $this->sent[1]['url']);
        self::assertSame('https://api.moneta.cz/api/v4/vip/aisp/my/accounts/0012345679/balance', $this->sent[2]['url']);
        self::assertSame('https://api.moneta.cz/api/v4/vip/aisp/my/accounts/0012345679/transactions?fromDate=2026-12-01&toDate=2026-12-07&page=0&size=100', $this->sent[3]['url']);
    }

    public function testEveryRequestCarriesTheBearerAndAcceptHeaders(): void
    {
        $client = $this->client([$this->fixture('introspect.json'), $this->fixture('accounts.json'), $this->fixture('balance.json'), $this->fixture('transactions-pending.json')]);

        $client->expiry(self::TOKEN);
        $client->accounts(self::TOKEN);
        $client->balance(self::TOKEN, '0012345679');
        $client->bookedEntries(self::TOKEN, '0012345679', new \DateTimeImmutable('2026-12-01'), new \DateTimeImmutable('2026-12-07'));

        foreach (array_keys($this->sent) as $i) {
            $headers = $this->headers($i);
            self::assertContains('Authorization: Bearer '.self::TOKEN, $headers);
            self::assertContains('Accept: application/json', $headers);
        }
    }

    public function testTheExpiryIsReadFromTheIntrospection(): void
    {
        $expiry = $this->client([$this->fixture('introspect.json')])->expiry(self::TOKEN);

        self::assertSame('2027-03-01T09:00:00+00:00', $expiry?->format('c'));
    }

    public function testTheExpiryIsTheInstantInUtcAsTheDatabaseStoresIt(): void
    {
        $expiry = $this->client([$this->json(200, ['expiration' => '2027-03-05T20:40:00.000+01:00'])])->expiry(self::TOKEN);

        self::assertSame('UTC', $expiry?->getTimezone()->getName());
        self::assertSame('2027-03-05 19:40:00', $expiry->format('Y-m-d H:i:s'));
    }

    public function testEveryTokenParameterIsSensitive(): void
    {
        foreach ([HttpMonetaClient::class, SyncMonetaAccounts::class, ConnectMoneta::class] as $class) {
            foreach (new \ReflectionClass($class)->getMethods() as $method) {
                foreach ($method->getParameters() as $parameter) {
                    if ('token' === $parameter->getName()) {
                        self::assertNotSame([], $parameter->getAttributes(\SensitiveParameter::class), $class.'::'.$method->getName());
                    }
                }
            }
        }
    }

    public function testAnIntrospectionWithoutExpiryIsNull(): void
    {
        self::assertNull($this->client([$this->json(200, [])])->expiry(self::TOKEN));
    }

    public function testAccountsReadEveryPage(): void
    {
        $accounts = $this->client([$this->fixture('accounts.json', pageCount: 2), $this->fixture('accounts-page-2.json')])->accounts(self::TOKEN);

        self::assertCount(2, $this->sent);
        self::assertStringContainsString('page=0', $this->sent[0]['url']);
        self::assertStringContainsString('page=1', $this->sent[1]['url']);
        self::assertCount(2, $accounts);
        self::assertSame('0012345679', $accounts[0]->id);
        self::assertSame('CZ0606000000000012345679', $accounts[0]->iban);
        self::assertSame('CZK', $accounts[0]->currency->code());
        self::assertSame('Business account', $accounts[0]->product);
        self::assertSame('JAN EXAMPLE', $accounts[0]->owner);
        self::assertSame('CZ5306000000000098765431', $accounts[1]->iban);
        self::assertSame('EUR', $accounts[1]->currency->code());
    }

    public function testAnAccountWithoutAnIbanIsSkippedAndLoggedWithoutData(): void
    {
        $body = [
            'pageCount' => 1,
            'accounts' => [
                ['id' => '0012345679', 'currency' => 'CZK', 'identification' => ['other' => '12345679/0600'], 'ownersNames' => ['JAN EXAMPLE']],
            ],
        ];
        $logger = new class extends NullLogger {
            /** @var list<string> */
            public array $lines = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->lines[] = (\is_string($level) ? $level : 'level').' '.$message.' '.json_encode($context);
            }
        };
        $client = new HttpMonetaClient($this->http([$this->json(200, $body)]), $logger);

        self::assertSame([], $client->accounts(self::TOKEN));
        self::assertCount(1, $logger->lines);
        self::assertStringStartsWith('warning', $logger->lines[0]);
        self::assertStringNotContainsString('0012345679', $logger->lines[0]);
        self::assertStringNotContainsString('JAN', $logger->lines[0]);
    }

    public function testTheBalanceIsTheClosingBookedOne(): void
    {
        $balance = $this->client([$this->fixture('balance.json')])->balance(self::TOKEN, '0012345679');

        self::assertNotNull($balance);
        self::assertSame(12500000, $balance->amount->minor());
        self::assertSame('2026-12-07T19:18:13.751+00:00', $balance->on?->format('Y-m-d\TH:i:s.vP'));
    }

    public function testADebitBalanceIsNegative(): void
    {
        $body = ['balances' => [['amount' => ['currency' => 'CZK', 'value' => 100.5], 'creditDebitIndicator' => 'DBIT', 'date' => ['dateTime' => '2026-12-07T10:00:00.000Z'], 'type' => ['codeOrProprietary' => ['code' => 'CLBD']]]]];

        $balance = $this->client([$this->json(200, $body)])->balance(self::TOKEN, '1');

        self::assertSame(-10050, $balance?->amount->minor());
    }

    public function testNoClosingBalanceIsNull(): void
    {
        $body = ['balances' => [['amount' => ['currency' => 'CZK', 'value' => 1], 'type' => ['codeOrProprietary' => ['code' => 'CLAV']]]]];

        self::assertNull($this->client([$this->json(200, $body)])->balance(self::TOKEN, '1'));
    }

    public function testTransactionsStopAtThePageCount(): void
    {
        $entries = $this->client([$this->fixture('transactions-page-0.json'), $this->fixture('transactions-page-1.json')])
            ->bookedEntries(self::TOKEN, '0012345679', new \DateTimeImmutable('2026-12-01'), new \DateTimeImmutable('2026-12-07'));

        self::assertCount(2, $this->sent);
        self::assertStringContainsString('page=0', $this->sent[0]['url']);
        self::assertStringContainsString('page=1', $this->sent[1]['url']);
        self::assertSame(
            ['0012345679:20261207:00001:2612070000000000001', '0012345679:20261206:00002:2612060000000000002', '0012345679:20261205:00003:2612050000000000003'],
            array_map(static fn (\Foresi\Moneta\Application\Api\MonetaEntry $e): string => $e->reference, $entries),
        );
    }

    public function testAPagePastTheLastEndsPaging(): void
    {
        $entries = $this->client([
            $this->fixture('transactions-page-0.json', pageCount: 5),
            $this->fixture('error-404-page.json', 404),
        ])->bookedEntries(self::TOKEN, '0012345679', new \DateTimeImmutable('2026-12-01'), new \DateTimeImmutable('2026-12-07'));

        self::assertCount(2, $this->sent);
        self::assertCount(2, $entries);
    }

    public function testAnEmptyWindowThatAnswersWithPageNotFoundIsEmpty(): void
    {
        $entries = $this->client([$this->fixture('error-404-page.json', 404)])
            ->bookedEntries(self::TOKEN, '0012345679', new \DateTimeImmutable('2026-12-01'), new \DateTimeImmutable('2026-12-07'));

        self::assertSame([], $entries);
    }

    public function testPendingEntriesAreLeftOut(): void
    {
        $entries = $this->client([$this->fixture('transactions-pending.json')])
            ->bookedEntries(self::TOKEN, '0012345679', new \DateTimeImmutable('2026-12-01'), new \DateTimeImmutable('2026-12-07'));

        self::assertSame([], $entries);
    }

    public function testAnEntryIsReadFromTheCapturedShape(): void
    {
        $entries = $this->client([$this->fixture('transactions-page-0.json', pageCount: 1)])
            ->bookedEntries(self::TOKEN, '0012345679', new \DateTimeImmutable('2026-12-01'), new \DateTimeImmutable('2026-12-07'));

        [$in, $out] = $entries;
        self::assertSame(MovementDirection::Incoming, $in->direction);
        self::assertSame(1250050, $in->amount->minor());
        self::assertSame('2026-12-07', $in->bookedOn->format('Y-m-d'));
        self::assertSame('Example Customer s.r.o.', $in->counterName);
        self::assertSame('35 1234567890/0800', $in->counterAccount);
        self::assertNull($in->counterIban);
        self::assertSame('2026001', $in->variableSymbol);

        self::assertSame(MovementDirection::Outgoing, $out->direction);
        self::assertSame(480000, $out->amount->minor());
        self::assertSame('Example Supplier a.s.', $out->counterName);
        self::assertSame('27 4400556677/0800', $out->counterAccount);
        self::assertNull($out->variableSymbol, 'An empty variable symbol is none.');
    }

    public function testACounterIbanIsKeptWhenTheBankGivesOne(): void
    {
        $body = $this->entryBody(['relatedParties' => ['debtor' => ['name' => 'X'], 'debtorAccount' => ['identification' => ['iban' => 'CZ0606000000000012345679', 'other' => ['identification' => '12345679/0600']]]]]);

        $entries = $this->client([$this->json(200, $body)])->bookedEntries(self::TOKEN, '1', new \DateTimeImmutable('2026-12-01'), new \DateTimeImmutable('2026-12-07'));

        self::assertSame('CZ0606000000000012345679', $entries[0]->counterIban);
        self::assertSame('12345679/0600', $entries[0]->counterAccount);
    }

    public function testAReferenceThatIsNoVariableSymbolIsKeptAsTheMessage(): void
    {
        foreach (['RF18539007547034', 'VS:20260141 SS:42', 'Invoice 2026001 for December'] as $reference) {
            $body = $this->entryBody(['remittanceInformation' => ['structured' => ['creditorReferenceInformation' => ['reference' => $reference]]]]);

            $entries = $this->client([$this->json(200, $body)])->bookedEntries(self::TOKEN, '1', new \DateTimeImmutable('2026-12-01'), new \DateTimeImmutable('2026-12-07'));

            self::assertNull($entries[0]->variableSymbol, $reference);
            self::assertSame($reference, $entries[0]->message);
        }
    }

    public function testAReferenceMarkedAsAVariableSymbolIsOne(): void
    {
        foreach (['VS:20260141', 'VS: 20260141', 'VS 20260141', 'vs:20260141'] as $reference) {
            $body = $this->entryBody(['remittanceInformation' => ['structured' => ['creditorReferenceInformation' => ['reference' => $reference]]]]);

            $entries = $this->client([$this->json(200, $body)])->bookedEntries(self::TOKEN, '1', new \DateTimeImmutable('2026-12-01'), new \DateTimeImmutable('2026-12-07'));

            self::assertSame('20260141', $entries[0]->variableSymbol, $reference);
            self::assertNull($entries[0]->message, $reference);
        }
    }

    public function testLeadingZerosPastTenDigitsAreDroppedFromTheVariableSymbol(): void
    {
        $body = $this->entryBody(['remittanceInformation' => ['structured' => ['creditorReferenceInformation' => ['reference' => '0000002026001']]]]);

        $entries = $this->client([$this->json(200, $body)])->bookedEntries(self::TOKEN, '1', new \DateTimeImmutable('2026-12-01'), new \DateTimeImmutable('2026-12-07'));

        self::assertSame('2026001', $entries[0]->variableSymbol);
        self::assertNull($entries[0]->message);
    }

    public function testACounterIbanLongerThanAnyIbanIsNone(): void
    {
        $body = $this->entryBody(['relatedParties' => ['debtor' => ['name' => 'X'], 'debtorAccount' => ['identification' => ['iban' => str_repeat('A', 35), 'other' => ['identification' => '12345679/0600']]]]]);

        $entries = $this->client([$this->json(200, $body)])->bookedEntries(self::TOKEN, '1', new \DateTimeImmutable('2026-12-01'), new \DateTimeImmutable('2026-12-07'));

        self::assertNull($entries[0]->counterIban);
        self::assertSame('12345679/0600', $entries[0]->counterAccount);
    }

    public function testUnitsAreReadAsDecimalsNotFloats(): void
    {
        $body = ['pageCount' => 1, 'transactions' => [
            $this->entry('a', 1234.1),
            $this->entry('b', 0.3),
            $this->entry('c', 0.1),
            $this->entry('d', 0.2),
            $this->entry('e', 12500),
            $this->entry('f', 19.99),
            $this->entry('g', 4.35),
        ]];

        $entries = $this->client([$this->json(200, $body)])->bookedEntries(self::TOKEN, '1', new \DateTimeImmutable('2026-12-01'), new \DateTimeImmutable('2026-12-07'));

        $minor = array_map(static fn (\Foresi\Moneta\Application\Api\MonetaEntry $e): int => $e->amount->minor(), $entries);
        self::assertSame([123410, 30, 10, 20, 1250000, 1999, 435], $minor);
        self::assertSame(30, $entries[2]->amount->plus($entries[3]->amount)->minor());
    }

    public function testTheCurrencyOfTheEntryDecidesTheDecimals(): void
    {
        $body = ['pageCount' => 1, 'transactions' => [$this->entry('a', 10, 'JPY'), $this->entry('b', 10.5, 'EUR')]];

        $entries = $this->client([$this->json(200, $body)])->bookedEntries(self::TOKEN, '1', new \DateTimeImmutable('2026-12-01'), new \DateTimeImmutable('2026-12-07'));

        self::assertSame(10, $entries[0]->amount->minor());
        self::assertSame(1050, $entries[1]->amount->minor());
    }

    public function testAnAmountWithMoreDecimalsThanItsCurrencyIsRefused(): void
    {
        foreach ([[10.5, 'JPY'], [0.125, 'CZK']] as [$value, $currency]) {
            $failure = $this->failure([$this->json(200, ['pageCount' => 1, 'transactions' => [$this->entry('a', $value, $currency)]])]);

            self::assertSame('unexpected', $failure->code());
            self::assertStringNotContainsString((string) $value, $failure->getMessage());
        }
    }

    public function testAZeroOrNegativeEntryAmountIsRefused(): void
    {
        foreach ([0, -5, -0.5] as $value) {
            $failure = $this->failure([$this->json(200, ['pageCount' => 1, 'transactions' => [$this->entry('a', $value)]])]);

            self::assertSame('unexpected', $failure->code());
        }
    }

    public function test401IsRejected(): void
    {
        $failure = $this->failure([$this->fixture('error-401.json', 401)]);

        self::assertSame('rejected', $failure->code());
        self::assertNull($failure->oldestAllowed());
    }

    public function test401NarrNeedsApprovalWithTheOldestDay(): void
    {
        $body = ['errors' => [['error' => 'NARR', 'message' => 'Requested period is not available, the oldest allowed day is 2026-09-08']]];

        $failure = $this->failure([$this->json(401, $body)]);

        self::assertSame('history_needs_approval', $failure->code());
        self::assertSame('2026-09-08', $failure->oldestAllowed()?->format('Y-m-d'));
    }

    public function test401NarrWithoutADayHasNoOldestDay(): void
    {
        $failure = $this->failure([$this->fixture('error-401-narr.json', 401)]);

        self::assertSame('history_needs_approval', $failure->code());
        self::assertNull($failure->oldestAllowed());
    }

    public function test429IsRateLimited(): void
    {
        self::assertSame('rate_limited', $this->failure([$this->fixture('error-429.json', 429)])->code());
    }

    public function testAServerErrorIsUnavailable(): void
    {
        self::assertSame('unavailable', $this->failure([$this->json(503, [])])->code());
    }

    public function testATimeoutIsUnavailable(): void
    {
        $client = new HttpMonetaClient(new MockHttpClient(static fn (): never => throw new TransportException('Idle timeout reached')), new NullLogger());

        try {
            $client->accounts(self::TOKEN);
            self::fail('A timeout fails.');
        } catch (MonetaFailure $failure) {
            self::assertSame('unavailable', $failure->code());
        }
    }

    public function testAnUnknownStatusIsUnexpected(): void
    {
        self::assertSame('unexpected', $this->failure([$this->json(400, [])])->code());
    }

    public function testAnAnswerInAnUnknownShapeIsUnexpected(): void
    {
        $client = $this->client([new MockResponse('<html>', ['http_code' => 200])]);

        try {
            $client->accounts(self::TOKEN);
            self::fail('A broken answer fails.');
        } catch (MonetaFailure $failure) {
            self::assertSame('unexpected', $failure->code());
        }
    }

    public function testTheTokenNeverAppearsInAFailureMessage(): void
    {
        $answers = [
            [$this->fixture('error-401.json', 401)],
            [$this->fixture('error-401-narr.json', 401)],
            [$this->fixture('error-429.json', 429)],
            [$this->json(500, ['errors' => [['error' => 'X', 'message' => 'token '.self::TOKEN]]])],
            [$this->json(400, ['errors' => [['error' => 'X', 'message' => 'token '.self::TOKEN]]])],
            [new MockResponse('token '.self::TOKEN, ['http_code' => 200])],
        ];
        foreach ($answers as $responses) {
            $failure = $this->failure($responses);
            self::assertStringNotContainsString(self::TOKEN, $failure->getMessage());
            self::assertStringNotContainsString(self::TOKEN, (string) $failure);
        }

        $client = new HttpMonetaClient(new MockHttpClient(static fn (): never => throw new TransportException('Bearer '.self::TOKEN)), new NullLogger());
        try {
            $client->expiry(self::TOKEN);
            self::fail('A transport error fails.');
        } catch (MonetaFailure $failure) {
            self::assertStringNotContainsString(self::TOKEN, (string) $failure);
            self::assertNull($failure->getPrevious());
        }
    }

    /**
     * @param list<ResponseInterface> $responses
     */
    private function failure(array $responses): MonetaFailure
    {
        try {
            $this->client($responses)->bookedEntries(self::TOKEN, '1', new \DateTimeImmutable('2026-12-01'), new \DateTimeImmutable('2026-12-07'));
        } catch (MonetaFailure $failure) {
            return $failure;
        }
        self::fail('A failure was expected.');
    }

    /**
     * @param list<ResponseInterface> $responses
     */
    private function client(array $responses): HttpMonetaClient
    {
        return new HttpMonetaClient($this->http($responses), new NullLogger());
    }

    /**
     * @param list<ResponseInterface> $responses
     */
    private function http(array $responses): MockHttpClient
    {
        return new MockHttpClient(function (string $method, string $url, array $options) use (&$responses): ResponseInterface {
            $this->sent[] = ['method' => $method, 'url' => $url, 'options' => $options];

            return array_shift($responses) ?? self::fail('More requests than answers.');
        }, 'https://api.moneta.cz');
    }

    /**
     * @return list<string>
     */
    private function headers(int $index): array
    {
        $headers = $this->sent[$index]['options']['normalized_headers'] ?? [];
        self::assertIsArray($headers);
        $lines = [];
        foreach ($headers as $values) {
            self::assertIsArray($values);
            foreach ($values as $line) {
                self::assertIsString($line);
                $lines[] = $line;
            }
        }

        return $lines;
    }

    private function fixture(string $name, int $status = 200, ?int $pageCount = null): ResponseInterface
    {
        $body = json_decode((string) file_get_contents(self::FIXTURES.$name), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($body);
        if (null !== $pageCount) {
            $body['pageCount'] = $pageCount;
        }

        return $this->json($status, $body);
    }

    /**
     * @param array<mixed> $body
     */
    private function json(int $status, array $body): ResponseInterface
    {
        return new MockResponse(json_encode($body, \JSON_THROW_ON_ERROR), ['http_code' => $status, 'response_headers' => ['Content-Type: application/json']]);
    }

    /**
     * @return array<mixed>
     */
    private function entry(string $reference, int|float $value, string $currency = 'CZK'): array
    {
        return [
            'amount' => ['currency' => $currency, 'value' => $value],
            'bookingDate' => ['date' => '2026-12-07'],
            'creditDebitIndicator' => 'CRDT',
            'entryReference' => $reference,
            'status' => 'BOOK',
        ];
    }

    /**
     * @param array<mixed> $details
     *
     * @return array<mixed>
     */
    private function entryBody(array $details): array
    {
        return ['pageCount' => 1, 'transactions' => [$this->entry('x', 1) + ['entryDetails' => ['transactionDetails' => $details]]]];
    }
}
