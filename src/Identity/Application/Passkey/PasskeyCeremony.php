<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Identity\Application\Passkey;

use Foresi\Identity\Domain\Passkey;

/**
 * The WebAuthn ceremonies (ADR 0057): the options for the browser, and the
 * checks of what it answers. Every answer must carry user verification, so a
 * passkey is two factors in one.
 */
interface PasskeyCeremony
{
    /** How long a begun ceremony waits for the browser's answer, in seconds. */
    public const int TIMEOUT = 300;

    /**
     * The options to create a passkey for this person, leaving out the authenticators that hold one already.
     *
     * @param list<string> $existingCredentialIds
     */
    public function registration(string $userHandle, string $email, string $displayName, array $existingCredentialIds): PasskeyChallenge;

    /**
     * @throws PasskeyRefused when the answer does not verify or the ceremony has expired
     */
    public function register(string $state, string $response): RegisteredCredential;

    /**
     * The options to sign in with any passkey of this instance: the person picks it, nothing is typed.
     */
    public function signIn(): PasskeyChallenge;

    /**
     * @throws PasskeyRefused when the answer cannot be read
     */
    public function claimed(string $response): ClaimedCredential;

    /**
     * @throws PasskeyRefused when the answer does not verify with this passkey or the ceremony has expired
     */
    public function verify(string $state, string $response, Passkey $passkey, string $userHandle): VerifiedAssertion;
}
