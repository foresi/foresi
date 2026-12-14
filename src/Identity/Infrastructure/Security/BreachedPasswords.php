<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Identity\Infrastructure\Security;

use Foresi\Identity\Application\BreachCheck;
use Foresi\Identity\Application\CompromisedPasswords;
use Psr\Log\LoggerInterface;
use Symfony\Component\Validator\Constraints\NotCompromisedPassword;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;

/**
 * Asks Have I Been Pwned (or APP_PASSWORD_BREACH_ENDPOINT) through Symfony's
 * NotCompromisedPassword: only the first five characters of the password's
 * SHA-1 leave the server (k-anonymity), never the password.
 * APP_PASSWORD_BREACH_CHECK=false turns it off for an installation without the
 * internet. When the service cannot be reached the answer is Unavailable and
 * the log says so; callers let the password through.
 */
final readonly class BreachedPasswords implements CompromisedPasswords
{
    public function __construct(private ValidatorInterface $validator, private LoggerInterface $logger)
    {
    }

    public function check(#[\SensitiveParameter] string $password): BreachCheck
    {
        try {
            $violations = $this->validator->validate($password, new NotCompromisedPassword(skipOnError: false));
        } catch (ExceptionInterface $unreachable) {
            $this->logger->warning('The list of breached passwords could not be asked; the password is let through.', ['exception' => $unreachable]);

            return BreachCheck::Unavailable;
        }

        return \count($violations) > 0 ? BreachCheck::Breached : BreachCheck::Clear;
    }
}
