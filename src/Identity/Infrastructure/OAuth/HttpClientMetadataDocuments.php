<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Identity\Infrastructure\OAuth;

use Foresi\Identity\Application\OAuth\ClientKeySets;
use Foresi\Identity\Application\OAuth\ClientMetadataDocuments;
use Foresi\Identity\Application\OAuth\OAuthRefused;
use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Reads client ID metadata documents and the JWK Sets they point to (ADR
 * 0036) without letting a client_id reach inside the network:
 * NoPrivateNetworkHttpClient refuses private, loopback, link-local and reserved
 * addresses, checked on every resolved address and again on the connected one,
 * so DNS rebinding does not help. Only https, no redirects, 5 seconds, and 5 kB
 * for a document, 20 kB for a key set (a few RSA keys of 4096 bits) at most.
 */
final readonly class HttpClientMetadataDocuments implements ClientMetadataDocuments, ClientKeySets
{
    public const int MAX_BYTES = 5120;
    public const int MAX_KEY_SET_BYTES = 20480;
    public const float TIMEOUT_SECONDS = 5.0;

    private HttpClientInterface $client;

    public function __construct(HttpClientInterface $client)
    {
        $this->client = new NoPrivateNetworkHttpClient($client);
    }

    public function fetch(string $url): array
    {
        return $this->read($url, self::MAX_BYTES, 'client ID metadata document');
    }

    public function fetchKeySet(string $url): array
    {
        return $this->read($url, self::MAX_KEY_SET_BYTES, 'JWK Set of the client');
    }

    /**
     * @return array<string, mixed>
     *
     * @throws OAuthRefused
     */
    private function read(string $url, int $maxBytes, string $what): array
    {
        $unreadable = static fn (string $why): OAuthRefused => OAuthRefused::toPerson(OAuthRefused::INVALID_CLIENT, \sprintf('The %s could not be read: %s.', $what, $why));
        $tooLarge = \sprintf('it is larger than %d kB', intdiv($maxBytes, 1024));
        if (!str_starts_with($url, 'https://')) {
            throw $unreadable('it is not an https URL');
        }
        try {
            $response = $this->client->request('GET', $url, [
                'headers' => ['Accept' => 'application/json'],
                'max_redirects' => 0,
                'timeout' => self::TIMEOUT_SECONDS,
                'max_duration' => self::TIMEOUT_SECONDS,
                // A bigger answer stops being read once it passes the limit.
                'on_progress' => static function (int $downloaded, int $size) use ($maxBytes, $what): void {
                    if ($downloaded > $maxBytes || $size > $maxBytes) {
                        throw new \LengthException(\sprintf('The %s is too large.', $what));
                    }
                },
            ]);
            if (200 !== $response->getStatusCode()) {
                throw $unreadable('the answer was not 200 OK');
            }
            $body = $response->getContent();
        } catch (ExceptionInterface|\LengthException $failure) {
            throw $unreadable($failure instanceof \LengthException || $failure->getPrevious() instanceof \LengthException ? $tooLarge : 'it could not be reached');
        }
        if (\strlen($body) > $maxBytes) {
            throw $unreadable($tooLarge);
        }
        try {
            $document = json_decode($body, true, 16, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw $unreadable('it is not JSON');
        }
        if (!\is_array($document) || array_is_list($document)) {
            throw $unreadable('it is not a JSON object');
        }
        // Members with numeric names mean nothing in client metadata or a key set.
        $members = [];
        foreach ($document as $name => $value) {
            if (\is_string($name)) {
                $members[$name] = $value;
            }
        }

        return $members;
    }
}
