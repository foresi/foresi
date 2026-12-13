<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Identity\Integration\Ui\Security;

use Foresi\Identity\Integration\Ui\Security\BreachedPasswordGate;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * After the change the person goes on to the page first asked for, and only to
 * a page of this instance.
 */
final class BreachedPasswordGateTest extends TestCase
{
    /**
     * @return iterable<string, array{mixed, ?string}>
     */
    public static function targets(): iterable
    {
        yield 'a page of this instance' => ['/account/profile?tab=1', '/account/profile?tab=1'];
        yield 'another host' => ['//evil.example.com/path', null];
        yield 'an absolute address' => ['https://evil.example.com/', null];
        yield 'none' => [null, null];
        yield 'not text' => [['/'], null];
    }

    #[DataProvider('targets')]
    public function testThePersonGoesOnToAPageOfThisInstanceOnly(mixed $stored, ?string $expected): void
    {
        $session = new Session(new MockArraySessionStorage());
        $session->set('_foresi_breached_password', true);
        $session->set('_foresi_breached_password_target', $stored);

        self::assertSame($expected, BreachedPasswordGate::release($session));
        self::assertFalse(BreachedPasswordGate::isRequired($session));
        self::assertSame([], $session->all());
    }
}
