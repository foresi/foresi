<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Identity\Application\Passkey;

use Foresi\Identity\Application\Provider\WaysIn;
use Foresi\Identity\Application\UserRepository;
use Foresi\Identity\Domain\Passkey;
use Foresi\Identity\Domain\User;
use Psr\Clock\ClockInterface;

/**
 * A person adds, renames and removes their own passkeys (ADR 0059). Adding
 * one is a ceremony in two steps: the options for the browser, then its
 * answer with the name the person gave. The person is told of every passkey
 * added or removed by e-mail. Whether they confirmed it is them first is the
 * screen's to ask (RequiresReauthentication).
 */
final readonly class ManagePasskeys
{
    public function __construct(
        private Passkeys $passkeys,
        private UserRepository $users,
        private PasskeyCeremony $ceremony,
        private PasskeyNotice $notice,
        private WaysIn $waysIn,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return list<Passkey>
     */
    public function of(string $userId): array
    {
        return $this->passkeys->of($userId);
    }

    /**
     * @throws PasskeyRefused
     */
    public function mine(string $userId, string $passkeyId): Passkey
    {
        foreach ($this->passkeys->of($userId) as $passkey) {
            if ($passkey->id() === $passkeyId) {
                return $passkey;
            }
        }

        throw PasskeyRefused::notFound();
    }

    /**
     * The options to create a passkey; the person's handle is made the first time.
     *
     * @throws PasskeyRefused
     */
    public function begin(string $userId): PasskeyChallenge
    {
        $user = $this->user($userId);
        $this->guardRoom($userId);
        $handle = $user->webauthnUserHandle();
        $this->users->save($user);

        return $this->ceremony->registration($handle, $user->email(), $user->displayName(), array_map(static fn (Passkey $passkey): string => $passkey->credentialId(), $this->passkeys->of($userId)));
    }

    /**
     * The browser's answer to begin(), with the name the person gave the passkey.
     *
     * @throws PasskeyRefused
     */
    public function add(string $userId, string $state, string $response, string $name): Passkey
    {
        $user = $this->user($userId);
        $name = $this->name($name);
        $this->guardRoom($userId);
        $credential = $this->ceremony->register($state, $response);
        if ($this->passkeys->byCredentialId($credential->credentialId) instanceof Passkey) {
            throw PasskeyRefused::alreadyAdded();
        }
        $now = $this->clock->now();
        $passkey = new Passkey($userId, $name, $credential->credentialId, $credential->publicKey, $credential->signCount, $credential->transports, $credential->aaguid, $credential->backupEligible, $credential->backupState, $now);
        $this->passkeys->save($passkey);
        $this->notice->send($user, PasskeyChange::Added, $passkey->name(), $now);

        return $passkey;
    }

    /**
     * @throws PasskeyRefused
     */
    public function rename(string $userId, string $passkeyId, string $name): Passkey
    {
        $passkey = $this->mine($userId, $passkeyId);
        $passkey->rename($this->name($name));
        $this->passkeys->save($passkey);

        return $passkey;
    }

    /**
     * The passkey no longer signs the person in. It stays on their device until they delete it there.
     * It is refused when it is the last way in of a person without a password (WaysIn).
     *
     * @throws PasskeyRefused
     */
    public function remove(string $userId, string $passkeyId): Passkey
    {
        $user = $this->user($userId);
        $passkey = $this->mine($userId, $passkeyId);
        $this->waysIn->denyRemovingLast($user, $passkey);
        $this->passkeys->remove($passkey);
        $this->notice->send($user, PasskeyChange::Removed, $passkey->name(), $this->clock->now());

        return $passkey;
    }

    /**
     * @throws PasskeyRefused
     */
    private function name(string $name): string
    {
        try {
            return Passkey::usableName($name);
        } catch (\InvalidArgumentException $invalid) {
            throw PasskeyRefused::name('' === trim($name) ? PasskeyRefused::NAME_BLANK : PasskeyRefused::NAME_TOO_LONG, $invalid->getMessage());
        }
    }

    /**
     * @throws PasskeyRefused
     */
    private function guardRoom(string $userId): void
    {
        if ($this->passkeys->count($userId) >= Passkey::MAX_PER_PERSON) {
            throw PasskeyRefused::tooMany();
        }
    }

    /**
     * @throws PasskeyRefused
     */
    private function user(string $userId): User
    {
        return $this->users->findById($userId) ?? throw PasskeyRefused::notFound();
    }
}
