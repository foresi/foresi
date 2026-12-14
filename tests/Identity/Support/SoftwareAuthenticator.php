<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Identity\Support;

/**
 * A passkey in software for the tests: one P-256 key that answers WebAuthn
 * options as a browser with a platform authenticator would, with the bytes
 * the specification defines (CBOR attestation object with the "none" format,
 * authenticator data, client data JSON and an ES256 signature). Each part can
 * be bent to test a refusal: no user verification, another origin, a counter
 * that does not grow.
 */
final class SoftwareAuthenticator
{
    public bool $userVerified = true;
    public bool $synced = false;
    public string $origin = 'http://localhost';
    public int $signCount = 0;
    public readonly string $credentialId;
    /** The user handle the passkey keeps from its creation, raw bytes. */
    public ?string $userHandle = null;
    private readonly \OpenSSLAsymmetricKey $key;

    public function __construct(public string $rpId = 'localhost')
    {
        $key = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => \OPENSSL_KEYTYPE_EC]);
        if (false === $key) {
            throw new \RuntimeException('OpenSSL made no key.');
        }
        $this->key = $key;
        $this->credentialId = random_bytes(16);
    }

    /**
     * The browser's answer to navigator.credentials.create() for these options, as JSON.
     */
    public function create(string $optionsJson): string
    {
        $options = json_decode($optionsJson, true, 16, \JSON_THROW_ON_ERROR);
        \assert(\is_array($options) && \is_array($options['user']) && \is_string($options['user']['id']) && \is_string($options['challenge']));
        $this->userHandle = $this->decode($options['user']['id']);
        $clientData = $this->clientData('webauthn.create', $options['challenge']);
        $attested = str_repeat("\0", 16).pack('n', \strlen($this->credentialId)).$this->credentialId.$this->coseKey();
        $authData = $this->authData(0x40).$attested;
        $attestation = "\xA3".$this->text('fmt').$this->text('none').$this->text('attStmt')."\xA0".$this->text('authData').$this->bytes($authData);

        return json_encode([
            'id' => self::encode($this->credentialId),
            'rawId' => self::encode($this->credentialId),
            'type' => 'public-key',
            'response' => [
                'clientDataJSON' => self::encode($clientData),
                'attestationObject' => self::encode($attestation),
                'transports' => ['internal', 'hybrid'],
            ],
            'clientExtensionResults' => new \stdClass(),
        ], \JSON_THROW_ON_ERROR);
    }

    /**
     * The browser's answer to navigator.credentials.get() for these options, as JSON.
     */
    public function get(string $optionsJson): string
    {
        $options = json_decode($optionsJson, true, 16, \JSON_THROW_ON_ERROR);
        \assert(\is_array($options) && \is_string($options['challenge']));
        $clientData = $this->clientData('webauthn.get', $options['challenge']);
        $authData = $this->authData(0);
        if (!openssl_sign($authData.hash('sha256', $clientData, true), $signature, $this->key, \OPENSSL_ALGO_SHA256) || !\is_string($signature)) {
            throw new \RuntimeException('OpenSSL did not sign.');
        }

        return json_encode([
            'id' => self::encode($this->credentialId),
            'rawId' => self::encode($this->credentialId),
            'type' => 'public-key',
            'response' => [
                'clientDataJSON' => self::encode($clientData),
                'authenticatorData' => self::encode($authData),
                'signature' => self::encode($signature),
                'userHandle' => null === $this->userHandle ? null : self::encode($this->userHandle),
            ],
            'clientExtensionResults' => new \stdClass(),
        ], \JSON_THROW_ON_ERROR);
    }

    public function credentialIdBase64Url(): string
    {
        return self::encode($this->credentialId);
    }

    public static function encode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    private function clientData(string $type, string $challenge): string
    {
        return json_encode(['type' => $type, 'challenge' => $challenge, 'origin' => $this->origin, 'crossOrigin' => false], \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES);
    }

    private function authData(int $extraFlags): string
    {
        // User present, verified when asked, and the backup bits of a synced passkey.
        $flags = 0x01 | ($this->userVerified ? 0x04 : 0) | ($this->synced ? 0x08 | 0x10 : 0) | $extraFlags;

        return hash('sha256', $this->rpId, true).\chr($flags).pack('N', $this->signCount);
    }

    /**
     * The COSE_Key of the public key: {1: 2 (EC2), 3: -7 (ES256), -1: 1 (P-256), -2: x, -3: y}.
     */
    private function coseKey(): string
    {
        $details = openssl_pkey_get_details($this->key);
        \assert(\is_array($details) && \is_array($details['ec']) && \is_string($details['ec']['x']) && \is_string($details['ec']['y']));
        $x = str_pad($details['ec']['x'], 32, "\0", \STR_PAD_LEFT);
        $y = str_pad($details['ec']['y'], 32, "\0", \STR_PAD_LEFT);

        return "\xA5\x01\x02\x03\x26\x20\x01\x21\x58\x20".$x."\x22\x58\x20".$y;
    }

    private function text(string $text): string
    {
        return \chr(0x60 + \strlen($text)).$text;
    }

    private function bytes(string $bytes): string
    {
        return "\x59".pack('n', \strlen($bytes)).$bytes;
    }

    private function decode(string $base64url): string
    {
        $bytes = base64_decode(strtr($base64url, '-_', '+/'), true);
        \assert(\is_string($bytes));

        return $bytes;
    }
}
