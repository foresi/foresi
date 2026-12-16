<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Identity\Domain;

use Foresi\Identity\Domain\ExternalIdentity;
use Foresi\Identity\Domain\SignInProvider;
use Foresi\Identity\Domain\SignInProviderKind;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A sign-in provider keeps an https issuer, a name and a client; an identity
 * linked through it is its issuer and subject, never its e-mail (ADR 0060).
 */
final class SignInProviderTest extends TestCase
{
    public function testAProviderKeepsWhatTheOwnerGaveTrimmed(): void
    {
        $provider = $this->provider(name: '  Okta  ', clientId: ' client-1 ');

        self::assertSame('Okta', $provider->name());
        self::assertSame('client-1', $provider->clientId());
        self::assertSame(SignInProviderKind::Oidc, $provider->kind());
        self::assertSame('https://id.example.com', $provider->discoveryUrl());
        self::assertSame('https://id.example.com', $provider->issuer());
        self::assertSame('sealed:secret', $provider->clientSecretSealed());
        self::assertTrue($provider->isEnabled());
        self::assertEquals(new \DateTimeImmutable('2026-12-15 09:00:00'), $provider->createdAt());
        self::assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', $provider->id());
    }

    public function testAProviderIsChangedAndTurnedOff(): void
    {
        $provider = $this->provider();

        self::assertFalse($provider->trustsProviderMfa(), 'The provider\'s multi-factor sign-in is not trusted at first.');

        $provider->change(' Work ', ' client-2 ', false, true);
        $provider->replaceSecret('sealed:other');

        self::assertSame('Work', $provider->name());
        self::assertSame('client-2', $provider->clientId());
        self::assertFalse($provider->isEnabled());
        self::assertTrue($provider->trustsProviderMfa());
        self::assertSame('sealed:other', $provider->clientSecretSealed());

        $provider->change('Work', 'client-2', true, false);
        self::assertFalse($provider->trustsProviderMfa());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unusableIssuers(): iterable
    {
        yield 'plain http' => ['http://id.example.com'];
        yield 'no scheme' => ['id.example.com'];
        yield 'a query' => ['https://id.example.com/?tenant=1'];
        yield 'a fragment' => ['https://id.example.com/#a'];
        yield 'a user' => ['https://user:pass@id.example.com'];
        yield 'a user without a password' => ['https://user@id.example.com'];
        yield 'no host' => ['https:///path'];
        yield 'too long' => ['https://id.example.com/'.str_repeat('a', 240)];
    }

    #[DataProvider('unusableIssuers')]
    public function testAnIssuerIsAnHttpsAddressWithoutAQuery(string $issuer): void
    {
        $this->expectException(\InvalidArgumentException::class);

        SignInProvider::usableIssuer($issuer);
    }

    public function testAnIssuerLosesItsTrailingSlash(): void
    {
        self::assertSame('https://id.example.com/realms/firm', SignInProvider::usableIssuer(' https://id.example.com/realms/firm/ '));
        self::assertSame('https://id.example.com/'.str_repeat('a', 232), SignInProvider::usableIssuer('https://id.example.com/'.str_repeat('a', 232)));
    }

    public function testANameIsNeededAndShort(): void
    {
        self::assertSame(str_repeat('a', 80), SignInProvider::usableName(str_repeat('a', 80)));
        self::assertSame(str_repeat('é', 80), SignInProvider::usableName(str_repeat('é', 80)), 'A name is counted in characters.');
        foreach (['  ', str_repeat('a', 81)] as $name) {
            try {
                SignInProvider::usableName($name);
                self::fail('The name was taken.');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    #[\PHPUnit\Framework\Attributes\DoesNotPerformAssertions]
    public function testAProviderKeepsUsableAddressesOnly(): void
    {
        foreach ([['http://id.example.com', 'https://id.example.com'], ['https://id.example.com', 'http://id.example.com']] as [$discoveryUrl, $issuer]) {
            try {
                new SignInProvider('Okta', SignInProviderKind::Oidc, $discoveryUrl, $issuer, 'client', 'sealed:secret', new \DateTimeImmutable());
                self::fail('The provider was made.');
            } catch (\InvalidArgumentException) {
            }
        }
    }

    public function testAClientIdAndASecretAreNeeded(): void
    {
        foreach ([['', 'sealed:secret'], [str_repeat('a', 256), 'sealed:secret'], ['client', '']] as [$clientId, $secret]) {
            try {
                $this->provider(clientId: $clientId, secret: $secret);
                self::fail('The provider was made.');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        self::assertSame(str_repeat('a', 255), $this->provider(clientId: str_repeat('a', 255))->clientId());
    }

    public function testTheKindsKnowWhereTheirConfigurationIs(): void
    {
        self::assertSame('https://accounts.google.com', SignInProviderKind::Google->discoveryUrl('ignored'));
        self::assertSame('https://login.microsoftonline.com/example.onmicrosoft.com/v2.0', SignInProviderKind::Microsoft->discoveryUrl(' Example.onmicrosoft.com '));
        self::assertSame('https://id.example.com', SignInProviderKind::Oidc->discoveryUrl('https://id.example.com/'));
        self::assertNull(SignInProviderKind::Google->asksFor());
        self::assertSame('directory', SignInProviderKind::Microsoft->asksFor());
        self::assertSame('issuer', SignInProviderKind::Oidc->asksFor());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unusableDirectories(): iterable
    {
        yield 'every directory' => ['common'];
        yield 'every organisation' => ['Organizations'];
        yield 'personal accounts' => ['consumers'];
        yield 'blank' => [''];
        yield 'a path' => ['firm/../other'];
        yield 'a query' => ['firm?x=1'];
    }

    #[DataProvider('unusableDirectories')]
    public function testMicrosoftNeedsTheFirmsOwnDirectory(string $directory): void
    {
        $this->expectException(\InvalidArgumentException::class);

        SignInProviderKind::Microsoft->discoveryUrl($directory);
    }

    public function testAnIdentityMatchesItsIssuerSubjectAndDirectory(): void
    {
        $identity = new ExternalIdentity('user-1', 'provider-1', 'https://id.example.com', 'subject-1', 'tenant-1', 'person@example.com', new \DateTimeImmutable('2026-12-15 09:00:00'));

        self::assertTrue($identity->matches('https://id.example.com', 'subject-1', 'tenant-1'));
        self::assertFalse($identity->matches('https://id.example.com', 'subject-1', 'tenant-2'));
        self::assertFalse($identity->matches('https://id.example.com', 'subject-1', null));
        self::assertFalse($identity->matches('https://id.example.com', 'subject-2', 'tenant-1'));
        self::assertFalse($identity->matches('https://other.example.com', 'subject-1', 'tenant-1'));
        self::assertSame('person@example.com', $identity->emailAtLink());
        self::assertSame('tenant-1', $identity->tenantId());
        self::assertNull($identity->lastUsedAt());

        $identity->used(new \DateTimeImmutable('2026-12-16 09:00:00'));
        self::assertEquals(new \DateTimeImmutable('2026-12-16 09:00:00'), $identity->lastUsedAt());
    }

    public function testAnIdentityWithoutADirectoryMatchesAnyDirectory(): void
    {
        $identity = new ExternalIdentity('user-1', 'provider-1', 'https://id.example.com', 'subject-1', '', '', new \DateTimeImmutable('2026-12-15 09:00:00'));

        self::assertNull($identity->tenantId());
        self::assertNull($identity->emailAtLink());
        self::assertTrue($identity->matches('https://id.example.com', 'subject-1', 'any'));
        self::assertNull(new ExternalIdentity('user-1', 'provider-1', 'https://id.example.com', 'subject-1', null, str_repeat('a', 256), new \DateTimeImmutable())->emailAtLink());
        self::assertSame(str_repeat('a', 255), new ExternalIdentity('user-1', 'provider-1', 'https://id.example.com', 'subject-1', null, str_repeat('a', 255), new \DateTimeImmutable())->emailAtLink());
        self::assertSame(str_repeat('é', 255), new ExternalIdentity('user-1', 'provider-1', 'https://id.example.com', 'subject-1', null, str_repeat('é', 255), new \DateTimeImmutable())->emailAtLink(), 'An address is counted in characters.');
    }

    public function testAnIdentityNeedsItsIssuerAndASubject(): void
    {
        foreach ([['', 'subject'], ['https://id.example.com', ''], ['https://id.example.com', str_repeat('s', 256)]] as [$issuer, $subject]) {
            try {
                new ExternalIdentity('user-1', 'provider-1', $issuer, $subject, null, null, new \DateTimeImmutable());
                self::fail('The identity was made.');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        self::assertSame(str_repeat('s', 255), new ExternalIdentity('user-1', 'provider-1', 'https://id.example.com', str_repeat('s', 255), null, null, new \DateTimeImmutable())->subject());
    }

    private function provider(string $name = 'Okta', string $clientId = 'client-1', string $secret = 'sealed:secret'): SignInProvider
    {
        return new SignInProvider($name, SignInProviderKind::Oidc, 'https://id.example.com', 'https://id.example.com', $clientId, $secret, new \DateTimeImmutable('2026-12-15 09:00:00'));
    }
}
