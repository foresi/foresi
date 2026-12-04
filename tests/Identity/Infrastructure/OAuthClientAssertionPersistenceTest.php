<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Identity\Infrastructure;

use Doctrine\ORM\EntityManagerInterface;
use Foresi\Identity\Application\OAuth\OAuthStore;
use Foresi\Identity\Domain\OAuth\ClientAuthMethod;
use Foresi\Identity\Domain\OAuth\OAuthClient;
use Foresi\Identity\Domain\OAuth\OAuthClientKind;
use Foresi\Identity\Domain\OAuth\UsedClientAssertion;
use Foresi\Tests\Identity\Support\IdentityFixtures;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * A private_key_jwt client and the assertions it used, in the database: how
 * the client authenticates and its keys survive a reload, and a jti is
 * accepted once until its assertion expires.
 */
final class OAuthClientAssertionPersistenceTest extends KernelTestCase
{
    protected function setUp(): void
    {
        self::bootKernel();
        new IdentityFixtures($this->em())->rebuildSchema();
    }

    public function testAPrivateKeyJwtClientKeepsItsKeys(): void
    {
        $now = new \DateTimeImmutable('2026-12-04 10:00:00');
        $client = new OAuthClient('https://chatgpt.example.com/oauth/client.json', OAuthClientKind::Metadata, 'ChatGPT', ['https://chatgpt.example.com/cb'], $now);
        $client->authenticateWith(ClientAuthMethod::PrivateKeyJwt, 'RS256', 'https://chatgpt.example.com/oauth/jwks.json', null, $now);
        $client->keysRead(['keys' => [['kty' => 'RSA', 'kid' => 'one', 'n' => 'AQAB', 'e' => 'AQAB']]], $now);
        $this->store()->addClient($client);
        $this->store()->flush();
        $this->em()->clear();

        $loaded = $this->store()->clientByClientId('https://chatgpt.example.com/oauth/client.json');

        self::assertInstanceOf(OAuthClient::class, $loaded);
        self::assertSame(ClientAuthMethod::PrivateKeyJwt, $loaded->authMethod());
        self::assertSame('RS256', $loaded->signingAlg());
        self::assertSame('https://chatgpt.example.com/oauth/jwks.json', $loaded->jwksUri());
        self::assertSame(['one'], \Foresi\Tests\Identity\OAuth\OAuthTokensTest::kids($loaded->jwks()));
        self::assertEquals($now, $loaded->jwksReadAt());
    }

    public function testAJtiIsAcceptedOnceUntilItsAssertionExpires(): void
    {
        $now = new \DateTimeImmutable('2026-12-04 10:00:00');
        $client = '019a0000-0000-7000-8000-000000000001';
        $expires = $now->modify('+5 minutes');

        self::assertTrue($this->store()->useAssertion(new UsedClientAssertion($client, 'jti-1', $expires), $now));
        self::assertFalse($this->store()->useAssertion(new UsedClientAssertion($client, 'jti-1', $expires), $now->modify('+1 minute')));
        self::assertTrue($this->store()->useAssertion(new UsedClientAssertion('019a0000-0000-7000-8000-000000000002', 'jti-1', $expires), $now), 'Each client has its own jtis.');
        self::assertTrue($this->store()->useAssertion(new UsedClientAssertion($client, 'jti-1', $now->modify('+20 minutes')), $now->modify('+6 minutes')), 'An expired jti is forgotten.');
        self::assertEquals(1, $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM oauth_client_assertion'), 'Only the one that has not expired is kept.');
    }

    private function store(): OAuthStore
    {
        return self::getContainer()->get(OAuthStore::class);
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
