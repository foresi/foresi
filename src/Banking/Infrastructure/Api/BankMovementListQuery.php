<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Banking\Infrastructure\Api;

use Foresi\Banking\Application\Query\MovementSliceFilter;
use Foresi\Banking\Contract\MovementDirection;
use Foresi\Banking\Domain\MovementState;
use Symfony\Component\Serializer\Attribute\SerializedName;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * The query string of GET /api/v1/bank/movements, and the arguments of
 * foresi_search_bank_movements. Every parameter narrows the list.
 */
final readonly class BankMovementListQuery
{
    public const array STATES = ['recorded', 'unmatched', 'paired', 'own_transfer', 'owner_money', 'possible_duplicate'];
    public const array DIRECTIONS = ['incoming', 'outgoing'];

    public function __construct(
        #[Assert\Choice(choices: self::STATES)]
        public ?string $state = null,
        #[Assert\Choice(choices: self::DIRECTIONS)]
        public ?string $direction = null,
        #[SerializedName('account_id')]
        #[Assert\Uuid(versions: [Assert\Uuid::V7_MONOTONIC])]
        public ?string $accountId = null,
        #[SerializedName('booked_from')]
        #[Assert\Date]
        public ?string $bookedFrom = null,
        #[SerializedName('booked_to')]
        #[Assert\Date]
        public ?string $bookedTo = null,
        #[Assert\Length(max: 100)]
        public ?string $q = null,
        #[Assert\Range(min: 1, max: 100)]
        public int $limit = 25,
        public ?string $cursor = null,
    ) {
    }

    public function filter(): MovementSliceFilter
    {
        return new MovementSliceFilter(
            null === $this->state ? null : MovementState::from($this->state),
            null === $this->direction ? null : MovementDirection::from($this->direction),
            null === $this->accountId ? null : strtolower($this->accountId),
            null === $this->bookedFrom ? null : new \DateTimeImmutable($this->bookedFrom),
            null === $this->bookedTo ? null : new \DateTimeImmutable($this->bookedTo),
            $this->q ?? '',
        );
    }
}
