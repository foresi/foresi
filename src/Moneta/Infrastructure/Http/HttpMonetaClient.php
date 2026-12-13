<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Moneta\Infrastructure\Http;

use Foresi\Banking\Contract\MovementDirection;
use Foresi\Moneta\Application\Api\MonetaAccountInfo;
use Foresi\Moneta\Application\Api\MonetaBalance;
use Foresi\Moneta\Application\Api\MonetaEntry;
use Foresi\Moneta\Application\MonetaClient;
use Foresi\Moneta\Application\MonetaFailure;
use Foresi\Shared\Domain\Currency;
use Foresi\Shared\Domain\Money;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * The MONETA API with the access token of one connection. Every request is a
 * GET. The HTTP status decides what a failure is; the body is read only for the
 * error code NARR and the oldest day it may name. A token and a body never go
 * into a message or a log line.
 */
final readonly class HttpMonetaClient implements MonetaClient
{
    public const string INTROSPECT = '/api/v1/vip/token/introspect';
    public const string ACCOUNTS = '/api/v4/vip/aisp/my/accounts';
    public const int PAGE_SIZE = 100;
    /** A Czech variable symbol is up to ten digits. */
    private const int MAX_VARIABLE_SYMBOL = 10;
    /** No IBAN is longer (ISO 13616). */
    private const int MAX_IBAN = 34;

    public function __construct(
        #[Autowire(service: 'moneta.client')]
        private HttpClientInterface $http,
        private LoggerInterface $logger,
    ) {
    }

    public function expiry(#[\SensitiveParameter] string $token): ?\DateTimeImmutable
    {
        $answer = $this->fetch($token, self::INTROSPECT) ?? throw MonetaFailure::unexpected('MONETA answered in an unknown shape.');
        $expiration = $answer['expiration'] ?? null;
        if (!\is_string($expiration) || '' === $expiration) {
            return null;
        }
        try {
            // The database keeps the wall time without its zone, so the instant is handed on in UTC.
            return new \DateTimeImmutable($expiration)->setTimezone(new \DateTimeZone('UTC'));
        } catch (\Exception) {
            throw MonetaFailure::unexpected('MONETA answered in an unknown shape.');
        }
    }

    public function accounts(#[\SensitiveParameter] string $token): array
    {
        $accounts = [];
        foreach ($this->pages($token, self::ACCOUNTS, [], 'accounts') as $row) {
            $id = $row['id'] ?? null;
            $iban = $this->path($row, ['identification', 'iban']);
            if (!\is_string($id) || '' === $id) {
                throw MonetaFailure::unexpected('MONETA answered in an unknown shape.');
            }
            if (!\is_string($iban) || '' === $iban) {
                $this->logger->warning('A MONETA account without an IBAN is skipped.');
                continue;
            }
            $owners = $row['ownersNames'] ?? null;
            $product = $row['productI18N'] ?? null;
            try {
                $currency = Currency::of(\is_string($row['currency'] ?? null) ? $row['currency'] : '');
            } catch (\InvalidArgumentException) {
                throw MonetaFailure::unexpected('MONETA answered in an unknown shape.');
            }
            $accounts[] = new MonetaAccountInfo(
                $id,
                $iban,
                $currency,
                \is_string($product) && '' !== $product ? $product : null,
                \is_array($owners) && isset($owners[0]) && \is_string($owners[0]) && '' !== $owners[0] ? $owners[0] : null,
            );
        }

        return $accounts;
    }

    public function balance(#[\SensitiveParameter] string $token, string $accountId): ?MonetaBalance
    {
        $answer = $this->fetch($token, self::ACCOUNTS.'/'.rawurlencode($accountId).'/balance') ?? throw MonetaFailure::unexpected('MONETA answered in an unknown shape.');
        $balances = $answer['balances'] ?? null;
        if (!\is_array($balances)) {
            throw MonetaFailure::unexpected('MONETA answered in an unknown shape.');
        }
        foreach ($balances as $row) {
            if (!\is_array($row) || 'CLBD' !== $this->path($row, ['type', 'codeOrProprietary', 'code'])) {
                continue;
            }
            try {
                $money = $this->money($row['amount'] ?? null, 'DBIT' === ($row['creditDebitIndicator'] ?? null));
                $at = $this->path($row, ['date', 'dateTime']);

                return new MonetaBalance($money, \is_string($at) && '' !== $at ? new \DateTimeImmutable($at) : null);
            } catch (\InvalidArgumentException|\OverflowException|\DateMalformedStringException) {
                throw MonetaFailure::unexpected('MONETA answered in an unknown shape.');
            }
        }

        return null;
    }

    public function bookedEntries(#[\SensitiveParameter] string $token, string $accountId, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $entries = [];
        $query = ['fromDate' => $from->format('Y-m-d'), 'toDate' => $to->format('Y-m-d')];
        foreach ($this->pages($token, self::ACCOUNTS.'/'.rawurlencode($accountId).'/transactions', $query, 'transactions') as $row) {
            if ('BOOK' !== ($row['status'] ?? null)) {
                continue;
            }
            try {
                $entries[] = $this->entry($row);
            } catch (\InvalidArgumentException|\OverflowException|\DateMalformedStringException) {
                throw MonetaFailure::unexpected('MONETA answered in an unknown shape.');
            }
        }

        return $entries;
    }

    /**
     * @param array<mixed> $row
     */
    private function entry(array $row): MonetaEntry
    {
        $reference = $row['entryReference'] ?? null;
        $day = $this->path($row, ['bookingDate', 'date']);
        $direction = match ($row['creditDebitIndicator'] ?? null) {
            'CRDT' => MovementDirection::Incoming,
            'DBIT' => MovementDirection::Outgoing,
            default => throw new \InvalidArgumentException('Unknown direction.'),
        };
        if (!\is_string($reference) || '' === $reference || !\is_string($day)) {
            throw new \InvalidArgumentException('An entry without a reference or a day.');
        }
        $party = MovementDirection::Incoming === $direction ? 'debtor' : 'creditor';
        $name = $this->path($row, ['entryDetails', 'transactionDetails', 'relatedParties', $party, 'name']);
        $account = ['entryDetails', 'transactionDetails', 'relatedParties', $party.'Account', 'identification'];
        $number = $this->path($row, [...$account, 'other', 'identification']);
        $iban = $this->path($row, [...$account, 'iban']);
        $symbol = $this->path($row, ['entryDetails', 'transactionDetails', 'remittanceInformation', 'structured', 'creditorReferenceInformation', 'reference']);

        $amount = $this->money($row['amount'] ?? null, false);
        if ($amount->isZero() || $amount->isNegative()) {
            throw new \InvalidArgumentException('An entry amount is positive.');
        }
        $symbol = $this->text($symbol);
        $variableSymbol = $this->variableSymbol($symbol);
        $iban = $this->text($iban);

        return new MonetaEntry(
            $reference,
            $direction,
            $amount,
            new \DateTimeImmutable($day),
            $this->text($name),
            $this->text($number),
            null !== $iban && \strlen($iban) <= self::MAX_IBAN ? $iban : null,
            $variableSymbol,
            null,
            null,
            null === $variableSymbol ? $symbol : null,
        );
    }

    /**
     * The amount as an exact decimal: MONETA sends a JSON number, so it is
     * formatted with the minor digits of its currency before any arithmetic.
     */
    private function money(mixed $amount, bool $negative): Money
    {
        if (!\is_array($amount) || !\is_string($amount['currency'] ?? null)) {
            throw new \InvalidArgumentException('An amount without a currency.');
        }
        $currency = Currency::of($amount['currency']);
        $value = $amount['value'] ?? null;
        $decimal = match (true) {
            \is_int($value) => (string) $value,
            \is_float($value) && is_finite($value) => $this->exactDecimal($value, $currency),
            \is_string($value) && is_numeric($value) => $value,
            default => throw new \InvalidArgumentException('An amount without a value.'),
        };
        if ($negative && !str_starts_with($decimal, '-')) {
            $decimal = '-'.$decimal;
        }

        return Money::of($decimal, $currency);
    }

    /**
     * A float with more decimals than the currency has is refused, never rounded.
     */
    private function exactDecimal(float $value, Currency $currency): string
    {
        $decimal = number_format($value, $currency->minorUnits(), '.', '');
        if ((float) $decimal !== $value) {
            throw new \InvalidArgumentException('An amount with more decimals than its currency.');
        }

        return $decimal;
    }

    /**
     * The creditor reference is a variable symbol when it is up to ten digits;
     * leading zeros past ten are dropped, as they carry nothing. Any other
     * reference (an RF reference, a text) is no symbol: it goes to the message.
     */
    private function variableSymbol(?string $reference): ?string
    {
        // A payer's bank may send the symbol marked, as "VS:20260141".
        if (null === $reference || 1 !== preg_match('/^(?:VS\s*:?\s*)?(\d+)$/Di', $reference, $digits)) {
            return null;
        }
        $reference = $digits[1];
        if (\strlen($reference) > self::MAX_VARIABLE_SYMBOL) {
            $reference = ltrim($reference, '0');
        }

        return '' !== $reference && \strlen($reference) <= self::MAX_VARIABLE_SYMBOL ? $reference : null;
    }

    private function text(mixed $value): ?string
    {
        return \is_string($value) && '' !== trim($value) ? $value : null;
    }

    /**
     * @param array<mixed>               $data
     * @param non-empty-list<int|string> $keys
     */
    private function path(array $data, array $keys): mixed
    {
        foreach ($keys as $key) {
            if (!\is_array($data) || !\array_key_exists($key, $data)) {
                return null;
            }
            $data = $data[$key];
        }

        return $data;
    }

    /**
     * The rows of every page; a page past the last (404 PAGE_NOT_FOUND) ends it.
     *
     * @param array<string, string> $query
     *
     * @return \Generator<int, array<mixed>>
     */
    private function pages(#[\SensitiveParameter] string $token, string $path, array $query, string $key): \Generator
    {
        for ($page = 0;; ++$page) {
            $answer = $this->fetch($token, $path, $query + ['page' => $page, 'size' => self::PAGE_SIZE], true);
            if (null === $answer) {
                return;
            }
            $rows = $answer[$key] ?? null;
            $count = $answer['pageCount'] ?? null;
            if (!\is_array($rows) || !array_is_list($rows) || !\is_int($count)) {
                throw MonetaFailure::unexpected('MONETA answered in an unknown shape.');
            }
            foreach ($rows as $row) {
                if (!\is_array($row)) {
                    throw MonetaFailure::unexpected('MONETA answered in an unknown shape.');
                }
                yield $row;
            }
            if ($page + 1 >= $count) {
                return;
            }
        }
    }

    /**
     * @param array<string, scalar> $query
     *
     * @return array<mixed>|null null for a page past the last when $endsPaging
     */
    private function fetch(#[\SensitiveParameter] string $token, string $path, array $query = [], bool $endsPaging = false): ?array
    {
        try {
            $response = $this->http->request('GET', $path, [
                'query' => $query,
                'auth_bearer' => $token,
                'headers' => ['Accept' => 'application/json'],
            ]);
            $status = $response->getStatusCode();
            $content = $response->getContent(false);
        } catch (ExceptionInterface) {
            throw MonetaFailure::unavailable();
        }
        $decoded = json_decode($content, true);
        $body = \is_array($decoded) ? $decoded : [];
        $error = $this->path($body, ['errors', 0, 'error']);

        if (200 === $status) {
            return \is_array($decoded) ? $body : throw MonetaFailure::unexpected('MONETA answered in an unknown shape.');
        }
        if (404 === $status && $endsPaging && 'PAGE_NOT_FOUND' === $error) {
            return null;
        }
        if (401 === $status) {
            throw 'NARR' === $error ? MonetaFailure::historyNeedsApproval($this->oldestAllowed($body)) : MonetaFailure::rejected();
        }
        if (429 === $status) {
            throw MonetaFailure::rateLimited();
        }
        if ($status >= 500) {
            throw MonetaFailure::unavailable();
        }

        throw MonetaFailure::unexpected(\sprintf('MONETA answered with status %d.', $status));
    }

    /**
     * @param array<mixed> $body
     */
    private function oldestAllowed(array $body): ?\DateTimeImmutable
    {
        $message = $this->path($body, ['errors', 0, 'message']);
        if (\is_string($message) && 1 === preg_match('/\b(\d{4}-\d{2}-\d{2})\b/', $message, $found)) {
            try {
                return new \DateTimeImmutable($found[1]);
            } catch (\Exception) {
                return null;
            }
        }

        return null;
    }
}
