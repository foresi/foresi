<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Identity\Application\Passkey;

use Foresi\Identity\Application\UserRepository;
use Foresi\Identity\Domain\Passkey;
use Foresi\Identity\Domain\User;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Signing in with a passkey (ADR 0057): the browser offers the person's
 * passkeys for this host, the person picks one and verifies themselves on the
 * device, and the answer names the passkey and its person. The passkey must be
 * stored, belong to that person, and verify the answer. Every failure is the
 * same refusal, so the answers tell no one which passkeys exist.
 */
final readonly class SignInWithPasskey
{
    public function __construct(
        private Passkeys $passkeys,
        private UserRepository $users,
        private PasskeyCeremony $ceremony,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    public function begin(): PasskeyChallenge
    {
        return $this->ceremony->signIn();
    }

    /**
     * @return User the person the passkey signs in
     *
     * @throws PasskeyRefused
     */
    public function finish(string $state, string $response): User
    {
        try {
            $claimed = $this->ceremony->claimed($response);
        } catch (PasskeyRefused) {
            throw PasskeyRefused::signInFailed();
        }
        $passkey = $this->passkeys->byCredentialId($claimed->credentialId);
        $user = $passkey instanceof Passkey ? $this->users->findById($passkey->userId()) : null;
        if (!$passkey instanceof Passkey || !$user instanceof User || null === $claimed->userHandle || !$user->hasWebauthnUserHandle($claimed->userHandle)) {
            throw PasskeyRefused::signInFailed();
        }
        try {
            $assertion = $this->ceremony->verify($state, $response, $passkey, $claimed->userHandle);
        } catch (PasskeyRefused $refused) {
            $this->logger->notice('A passkey sign-in did not verify.', ['passkey' => $passkey->id(), 'reason' => $refused->getMessage()]);

            throw PasskeyRefused::EXPIRED === $refused->reason() ? $refused : PasskeyRefused::signInFailed();
        }
        $regressedBefore = $passkey->signCountRegressedAt();
        $passkey->used($assertion->signCount, $assertion->backupState, $this->clock->now());
        if ($passkey->signCountRegressedAt() !== $regressedBefore) {
            $this->logger->warning('A passkey signed in with a counter that did not grow; it may have been copied.', ['passkey' => $passkey->id(), 'user' => $user->id()]);
        }
        $this->passkeys->save($passkey);

        return $user;
    }
}
