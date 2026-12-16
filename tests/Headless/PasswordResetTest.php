<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Headless;

use Foresi\Identity\Application\CompromisedPasswords;
use Foresi\Identity\Application\MembershipDirectory;
use Foresi\Identity\Application\PasswordChangedNotice;
use Foresi\Identity\Application\PasswordHashing;
use Foresi\Identity\Application\PasswordPolicy;
use Foresi\Identity\Application\PasswordResetRefused;
use Foresi\Identity\Application\ResetPassword;
use Foresi\Identity\Application\UserRepository;
use Foresi\Identity\Infrastructure\Mail\SystemPasswordResetMailer;
use Foresi\Shared\Application\SystemMailer;
use Foresi\Shared\Infrastructure\Http\ScreenUrls;
use Foresi\Tests\Shared\Support\ScreenAddress;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Routing\Generator\UrlGenerator;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Forgot password lives on the screens: the link in its mail opens a page of Ui. An
 * installation without them has no such page, so no link is sent and the request is
 * refused with no_reset_page, as an invitation is with no_accept_page (ADR 0061). The
 * Headless set of the module subsets runs this with every module but Ui.
 */
final class PasswordResetTest extends KernelTestCase
{
    public function testTheResetIsOfferedExactlyWhereTheScreensAre(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        // Nothing asks for a reset without the screens, so the container keeps no ResetPassword: build it
        // on the installation's own routes.
        $routes = $container->get(UrlGeneratorInterface::class);
        $mailer = new SystemPasswordResetMailer($container->get(SystemMailer::class), $container->get(TranslatorInterface::class), $routes, $container->get(ScreenUrls::class), 'http://localhost', 'Foresi');
        $resets = new ResetPassword(
            self::createStub(UserRepository::class),
            self::createStub(MembershipDirectory::class),
            self::createStub(PasswordHashing::class),
            new PasswordPolicy(self::createStub(CompromisedPasswords::class), false),
            $mailer,
            self::createStub(PasswordChangedNotice::class),
            new MockClock(),
        );

        self::assertSame(ScreenAddress::installed(), $resets->available());
        if (!ScreenAddress::installed()) {
            $this->expectExceptionObject(new PasswordResetRefused(PasswordResetRefused::NO_RESET_PAGE));
            $resets->request('nobody@example.com');
        }
    }

    public function testWithoutTheResetPageTheMailerSaysSo(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $routes = new UrlGenerator(new RouteCollection(), new RequestContext());
        $mailer = new SystemPasswordResetMailer($container->get(SystemMailer::class), $container->get(TranslatorInterface::class), $routes, new ScreenUrls($routes), 'http://localhost', 'Foresi');

        self::assertTrue($mailer->isConfigured());
        self::assertFalse($mailer->available());
    }
}
