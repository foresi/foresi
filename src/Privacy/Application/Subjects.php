<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Privacy\Application;

use Foresi\Identity\Application\People;
use Foresi\Identity\Application\UserRepository;
use Foresi\Identity\Domain\User;
use Foresi\Party\Application\PartyDetails;
use Foresi\Party\Application\PartyQuery;
use Foresi\Party\Domain\Party;
use Foresi\Party\Domain\PartyEmail;
use Foresi\Party\Domain\PartyKind;
use Foresi\Privacy\Domain\PrivacyRequest;
use Foresi\Shared\Contract\Privacy\DataSubject;
use Foresi\Shared\Domain\Id;
use Psr\Clock\ClockInterface;

/**
 * The person a request is about, as the sources of the modules look for them
 * (ADR 0058): the contact and the user with their names and e-mail addresses,
 * the user's pending new address included.
 */
final readonly class Subjects
{
    public function __construct(
        private PartyQuery $parties,
        private PartyDetails $details,
        private UserRepository $users,
        private People $people,
        private ClockInterface $clock,
    ) {
    }

    /**
     * The contact and the user of a new request, checked: a contact that is a
     * person or a sole trader, a user of the firm, and with a guest's user the
     * contact it represents (ADR 0049).
     *
     * @return array{?string, ?string} the party id and the user id
     *
     * @throws PrivacyRefused subject_required, party_unknown, party_not_a_person, user_unknown
     */
    public function checked(?string $partyId, ?string $userId): array
    {
        $partyId = '' === trim($partyId ?? '') ? null : trim($partyId);
        $userId = '' === trim($userId ?? '') ? null : trim($userId);
        if (null === $partyId && null === $userId) {
            throw PrivacyRefused::invalid('subject_required', 'partyId', 'Name the contact the person is, their user, or both.');
        }
        if (null !== $userId) {
            $user = Id::isValid($userId) ? $this->users->findById($userId) : null;
            if (!$user instanceof User) {
                throw PrivacyRefused::invalid('user_unknown', 'userId', 'There is no user with this id.');
            }
            $partyId ??= $this->contactOf($userId);
        }
        if (null !== $partyId) {
            $party = Id::isValid($partyId) ? $this->parties->find($partyId) : null;
            if (!$party instanceof Party) {
                throw PrivacyRefused::invalid('party_unknown', 'partyId', 'There is no contact with this id.');
            }
            if (PartyKind::Company === $party->kind()) {
                throw PrivacyRefused::invalid('party_not_a_person', 'partyId', 'A request is about a natural person: a contact who is a person or a sole trader.');
            }
        }

        return [$partyId, $userId];
    }

    public function of(PrivacyRequest $request): DataSubject
    {
        return $this->ofIds(null === $request->partyId() ? [] : [$request->partyId()], null === $request->userId() ? [] : [$request->userId()]);
    }

    /**
     * The person of these contacts and users, with the names and e-mail
     * addresses they have now, such as in a restored database (ADR 0064).
     *
     * @param list<string> $partyIds
     * @param list<string> $userIds
     */
    public function ofIds(array $partyIds, array $userIds): DataSubject
    {
        $names = [];
        $emails = [];
        foreach ($partyIds as $partyId) {
            $party = $this->parties->find($partyId);
            if ($party instanceof Party) {
                $names[] = $party->displayName();
                $emails = [...$emails, ...array_map(static fn (PartyEmail $email): string => $email->address(), $this->details->emails($party))];
            }
        }
        foreach ($userIds as $userId) {
            $user = $this->users->findById($userId);
            if ($user instanceof User) {
                $names[] = $user->displayName();
                $emails[] = $user->email();
                $pending = $user->pendingEmail(\DateTimeImmutable::createFromInterface($this->clock->now()));
                if (null !== $pending) {
                    $emails[] = $pending;
                }
            }
        }

        return new DataSubject($partyIds, $userIds, $emails, $names);
    }

    /**
     * How the person is named on the screens: the contact's name, else the user's.
     */
    public function nameOf(PrivacyRequest $request): ?string
    {
        $party = null === $request->partyId() ? null : $this->parties->find($request->partyId());
        if ($party instanceof Party) {
            return $party->displayName();
        }
        $user = null === $request->userId() ? null : $this->users->findById($request->userId());

        return $user?->displayName();
    }

    private function contactOf(string $userId): ?string
    {
        $party = $this->people->membershipOf($userId)?->party();

        return $party instanceof Party && PartyKind::Company !== $party->kind() ? $party->id() : null;
    }
}
