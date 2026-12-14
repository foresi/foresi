<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Shared\Contract\Privacy;

/**
 * The natural person a request is about (ADR 0058): a contact of kind person
 * or sole trader, a user (staff or guest), or both, with the e-mail addresses
 * and names Foresi knows them by. A module finds its records by the ids and
 * the e-mail addresses, and the names are what erasure replaces in free text.
 *
 * @since module API 3.21
 */
final readonly class DataSubject
{
    /** @var list<string> */
    public array $partyIds;

    /** @var list<string> */
    public array $userIds;

    /** @var list<string> lowercase */
    public array $emailAddresses;

    /** @var list<string> */
    public array $names;

    /**
     * @param list<string> $partyIds       the contacts that are the person
     * @param list<string> $userIds        the users that are the person
     * @param list<string> $emailAddresses compared whatever their case
     * @param list<string> $names          as written, such as "Jana Nováková"
     */
    public function __construct(array $partyIds, array $userIds, array $emailAddresses = [], array $names = [])
    {
        if ([] === $partyIds && [] === $userIds) {
            throw new \InvalidArgumentException('A data subject is a contact or a user, or both.');
        }
        $this->partyIds = self::distinct($partyIds);
        $this->userIds = self::distinct($userIds);
        $this->emailAddresses = self::distinct(array_map(mb_strtolower(...), $emailAddresses));
        $this->names = self::distinct($names);
    }

    public function hasEmailAddress(string $address): bool
    {
        return \in_array(mb_strtolower(trim($address)), $this->emailAddresses, true);
    }

    /**
     * @param list<string> $values
     *
     * @return list<string>
     */
    private static function distinct(array $values): array
    {
        return array_values(array_unique(array_filter(array_map(trim(...), $values), static fn (string $value): bool => '' !== $value)));
    }
}
