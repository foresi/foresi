<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Identity\Application;

use Foresi\Shared\Contract\Language\Languages;

/**
 * Stores the language a user wants the application in.
 */
final readonly class ChangeLocale
{
    public function __construct(private UserRepository $users, private Languages $languages)
    {
    }

    /**
     * @throws \DomainException for a language the instance does not offer
     */
    public function __invoke(string $userId, string $locale): void
    {
        if (!$this->languages->has($locale)) {
            throw new \DomainException(\sprintf('Unsupported locale "%s".', $locale));
        }
        $user = $this->users->findById($userId) ?? throw new \DomainException('The user does not exist.');
        $user->changeLocale($locale);
        $this->users->save($user);
    }
}
