<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Timesheet\Domain;

use Doctrine\ORM\Mapping as ORM;
use Foresi\Identity\Contract\MembershipRef;
use Foresi\Shared\Domain\Currency;
use Foresi\Shared\Domain\Money;

/**
 * The hourly rate of a person: what their time is billed at when neither the
 * project nor its client has a rate. Only owners see it. One per membership;
 * a person without one has no row.
 */
#[ORM\Entity]
#[ORM\Table(name: 'person_hourly_rate')]
class PersonRate
{
    #[ORM\Id]
    #[ORM\Column(type: 'guid')]
    private string $id;

    #[ORM\Column(name: 'hourly_rate_minor', type: 'bigint')]
    private int $minor;

    #[ORM\Column(name: 'hourly_rate_currency', type: 'currency', length: 3, options: ['fixed' => true])]
    private Currency $currency;

    /**
     * @throws \DomainException for a negative rate
     */
    public function __construct(
        #[ORM\OneToOne(targetEntity: MembershipRef::class)]
        #[ORM\JoinColumn(name: 'membership_id', unique: true, nullable: false, onDelete: 'CASCADE')]
        private readonly MembershipRef $membership,
        Money $rate,
    ) {
        // The id is the membership's: one rate per person, and the copy from Identity keeps it so.
        $this->id = $membership->id();
        $this->change($rate);
    }

    public function membershipId(): string
    {
        return $this->membership->id();
    }

    /**
     * Zero is a rate, for work that is not charged.
     *
     * @throws \DomainException for a negative rate
     */
    public function change(Money $rate): void
    {
        if ($rate->isNegative()) {
            throw new \DomainException('An hourly rate is not negative.');
        }
        $this->minor = $rate->minor();
        $this->currency = $rate->currency();
    }

    public function rate(): Money
    {
        return Money::ofMinor($this->minor, $this->currency);
    }
}
