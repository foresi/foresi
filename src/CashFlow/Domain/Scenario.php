<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\CashFlow\Domain;

use Doctrine\ORM\Mapping as ORM;
use Foresi\Audit\Domain\Audited;
use Foresi\Shared\Domain\Id;

/**
 * A named version of the plan (ADR 0055). The facts, documents, recurring
 * invoices, the tax estimate and the bank, are the same in every scenario;
 * only the planned items that belong to it differ. Exactly one scenario is
 * the main one: the forecast, the figures and the minimum balance read it
 * unless another is asked for. The scenario the migration made has no name
 * of its own and shows as the main plan in the person's language until
 * someone renames it.
 */
#[ORM\Entity]
#[ORM\Table(name: 'cash_flow_scenario')]
class Scenario implements Audited
{
    public const int MAX_NAME = 60;

    #[ORM\Id]
    #[ORM\Column(type: 'guid')]
    private string $id;

    #[ORM\Column(type: 'string', length: self::MAX_NAME, nullable: true)]
    private ?string $name;

    public function __construct(
        ?string $name,
        #[ORM\Column(type: 'smallint')]
        private int $position,
        #[ORM\Column(type: 'boolean')]
        private bool $main,
        #[ORM\Column(name: 'created_at', type: 'datetime_immutable')]
        private readonly \DateTimeImmutable $createdAt,
    ) {
        $this->id = Id::generate();
        $this->name = null === $name ? null : $this->checked($name);
    }

    public function rename(string $name): void
    {
        $this->name = $this->checked($name);
    }

    public function moveTo(int $position): void
    {
        $this->position = $position;
    }

    public function makeMain(): void
    {
        $this->main = true;
    }

    public function stopBeingMain(): void
    {
        $this->main = false;
    }

    public function id(): string
    {
        return $this->id;
    }

    /**
     * The name someone gave it; null for the scenario the migration made, until it is renamed.
     */
    public function name(): ?string
    {
        return $this->name;
    }

    public function position(): int
    {
        return $this->position;
    }

    public function isMain(): bool
    {
        return $this->main;
    }

    public function createdAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    private function checked(string $name): string
    {
        $name = trim($name);
        if ('' === $name || mb_strlen($name) > self::MAX_NAME) {
            throw new \InvalidArgumentException(\sprintf('A scenario has a name of 1 to %d characters.', self::MAX_NAME));
        }

        return $name;
    }
}
