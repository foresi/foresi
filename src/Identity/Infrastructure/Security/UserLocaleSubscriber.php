<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Identity\Infrastructure\Security;

use Foresi\Identity\Application\UserRepository;
use Foresi\Identity\Domain\User;
use Foresi\Shared\Contract\Language\Languages;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Translation\LocaleSwitcher;

/**
 * Serves every page in the signed-in user's language. Anonymous requests keep
 * the language of the instance, which also serves someone whose language is
 * no longer offered, after the module that brought it was removed.
 */
final readonly class UserLocaleSubscriber
{
    public function __construct(
        private TokenStorageInterface $tokens,
        private UserRepository $users,
        private LocaleSwitcher $locales,
        private Languages $languages,
    ) {
    }

    // After the firewall (priority 8) has authenticated the user.
    #[AsEventListener(event: KernelEvents::REQUEST, priority: 0)]
    public function onRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $securityUser = $this->tokens->getToken()?->getUser();
        if (!$securityUser instanceof SecurityUser) {
            return;
        }

        $user = $this->users->findById($securityUser->id());
        if (!$user instanceof User) {
            return;
        }

        $locale = $this->languages->has($user->locale()) ? $user->locale() : $this->languages->default()->code;
        $event->getRequest()->setLocale($locale);
        $this->locales->setLocale($locale);
    }
}
