<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Identity\Application;

use Foresi\Audit\Application\AuditActor;
use Foresi\Identity\Contract\PersonRates;
use Foresi\Identity\Domain\Membership;
use Foresi\Identity\Domain\Role;
use Foresi\Party\Application\PartyQuery;
use Foresi\Shared\Domain\Money;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * What the owner changes about the people of the organisation: the role and the
 * contact a person represents, their hourly rate, whether they may still come
 * in, and their two-factor sign-in. The organisation always keeps an active owner.
 */
final readonly class ManagePeople
{
    public function __construct(
        private People $people,
        private PartyQuery $parties,
        private AuditActor $actor,
        private ClockInterface $clock,
        private LoggerInterface $logger,
        private ?PersonRates $rates = null,
    ) {
    }

    /**
     * @param ?string $contactId    the contact the person represents, null or empty for none
     * @param ?Money  $hourlyRate   what the person's time is billed at when neither its project nor its client has a rate; null for none.
     *                              Time tracking keeps it; without it the rate is ignored
     * @param bool    $linksContact whether the change sets the contact at all; when it does not, as without the
     *                              address book's field, the stored contact stays and $contactId is ignored
     *
     * @throws PeopleRefused
     */
    public function change(string $membershipId, Role $role, ?string $contactId, ?Money $hourlyRate, bool $linksContact = true): void
    {
        $membership = $this->membership($membershipId);
        $party = $membership->party();
        if ($linksContact) {
            $party = null === $contactId || '' === $contactId ? null : ($this->parties->find($contactId) ?? throw new PeopleRefused('contact'));
        }
        if (Role::Owner !== $role) {
            $this->keepAnOwner($membership);
        }
        $membership->changeRole($role, $party);
        $this->rates?->change($membershipId, $hourlyRate);
        $this->people->flush();
    }

    /**
     * @throws PeopleRefused
     */
    public function deactivate(string $membershipId): void
    {
        $membership = $this->membership($membershipId);
        if ($membership->user()->id() === $this->actor->userId()) {
            throw new PeopleRefused('self');
        }
        $this->keepAnOwner($membership);
        $membership->deactivate($this->clock->now());
        $this->people->flush();
    }

    /**
     * @throws PeopleRefused
     */
    public function reactivate(string $membershipId): void
    {
        $this->membership($membershipId)->reactivate();
        $this->people->flush();
    }

    /**
     * The operator resets anyone with app:user:reset-2fa.
     *
     * @throws PeopleRefused
     */
    public function resetTwoFactor(string $membershipId): void
    {
        $membership = $this->membership($membershipId);
        $user = $membership->user();
        $user->resetTwoFactor();
        $this->people->flush();
        $this->logger->notice('Two-factor sign-in was reset by an owner.', ['user' => $user->id(), 'by' => $this->actor->userId()]);
    }

    private function membership(string $id): Membership
    {
        return $this->people->membership($id) ?? throw new PeopleRefused('unknown');
    }

    private function keepAnOwner(Membership $membership): void
    {
        if (Role::Owner === $membership->role() && $membership->isActive() && $this->people->activeOwners() <= 1) {
            throw new PeopleRefused('last_owner');
        }
    }
}
