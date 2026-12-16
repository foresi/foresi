<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Identity\Infrastructure\Translation;

use Foresi\Identity\Application\UserNames;
use Foresi\Identity\Contract\MembershipRef;
use Foresi\Identity\Domain\Membership;
use Foresi\Identity\Domain\User;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * "Former user" in the language of the person reading.
 */
final readonly class TranslatedUserNames implements UserNames
{
    public function __construct(private TranslatorInterface $translator)
    {
    }

    public function of(User|MembershipRef $person): string
    {
        $user = $person instanceof Membership ? $person->user() : $person;
        if (!$user instanceof User) {
            return $person->displayName();
        }

        return $user->isErased() ? $this->formerUser() : $user->displayName();
    }

    public function formerUser(): string
    {
        return $this->translator->trans('people.former_user');
    }
}
