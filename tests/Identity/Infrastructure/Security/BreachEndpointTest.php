<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Identity\Infrastructure\Security;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Validator\Constraints\NotCompromisedPasswordValidator;

/**
 * APP_PASSWORD_BREACH_ENDPOINT reaches Symfony's breach check, whose
 * configuration key is not in Symfony's documentation, and the check asks
 * through a client with a short timeout.
 */
final class BreachEndpointTest extends KernelTestCase
{
    protected function tearDown(): void
    {
        unset($_SERVER['APP_PASSWORD_BREACH_ENDPOINT'], $_ENV['APP_PASSWORD_BREACH_ENDPOINT']);
        parent::tearDown();
    }

    public function testAnInstanceAsksItsOwnCopyOfTheRangeApi(): void
    {
        $_SERVER['APP_PASSWORD_BREACH_ENDPOINT'] = $_ENV['APP_PASSWORD_BREACH_ENDPOINT'] = 'https://pwned.example.com/range/%s';

        self::assertSame('https://pwned.example.com/range/%s', $this->endpoint());
    }

    public function testEmptyAsksHaveIBeenPwned(): void
    {
        $_SERVER['APP_PASSWORD_BREACH_ENDPOINT'] = $_ENV['APP_PASSWORD_BREACH_ENDPOINT'] = '';

        self::assertSame('https://api.pwnedpasswords.com/range/%s', $this->endpoint());
    }

    public function testTheCheckDoesNotAskThroughTheSharedClient(): void
    {
        self::bootKernel();
        $validator = self::getContainer()->get('validator.not_compromised_password');
        $client = new \ReflectionProperty(NotCompromisedPasswordValidator::class, 'httpClient')->getValue($validator);

        // BreachCheckTimeoutPass gave it a client of its own, with the short timeout.
        self::assertNotNull($client);
        self::assertNotSame(self::getContainer()->get('http_client'), $client);
    }

    private function endpoint(): string
    {
        self::bootKernel();
        $validator = self::getContainer()->get('validator.not_compromised_password');

        $endpoint = new \ReflectionProperty(NotCompromisedPasswordValidator::class, 'endpoint')->getValue($validator);
        self::assertIsString($endpoint);

        return $endpoint;
    }
}
