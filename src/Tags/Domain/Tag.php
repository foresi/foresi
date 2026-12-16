<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tags\Domain;

use Doctrine\ORM\Mapping as ORM;
use Foresi\Audit\Domain\Audited;
use Foresi\Shared\Domain\Id;

/**
 * A tag of the firm: one list for every kind of record (spec 36.18, D1). Names
 * are unique among the tags out of the trash: the index refuses an exact
 * duplicate, and the application refuses one differing only in case, which
 * SQLite and PostgreSQL would compare differently.
 *
 * Trashing a tag keeps its links: it shows on no record, its name is free, and
 * restored within 30 days it is back on the same records; then it is removed
 * for good with its links.
 */
#[ORM\Entity]
#[ORM\Table(name: 'tags_tag')]
#[ORM\UniqueConstraint(name: 'uniq_tags_tag_live_name', columns: ['live_name'])]
#[ORM\Index(name: 'idx_tags_tag_deleted', columns: ['deleted_at'])]
class Tag implements Audited
{
    public const int MAX_NAME = 60;

    #[ORM\Id]
    #[ORM\Column(type: 'guid')]
    private string $id;

    #[ORM\Column(type: 'string', length: self::MAX_NAME)]
    private string $name;

    // The name while the tag is out of the trash, null in it. Unique indexes ignore nulls on every
    // database, which a partial index cannot promise: Doctrine cannot read one back from SQLite.
    #[ORM\Column(name: 'live_name', type: 'string', length: self::MAX_NAME, nullable: true)]
    private ?string $liveName = null;

    #[ORM\Column(name: 'deleted_at', type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $deletedAt = null;

    /** The user who put the tag in the trash. */
    #[ORM\Column(name: 'deleted_by', type: 'guid', nullable: true)]
    private ?string $deletedBy = null;

    /**
     * @throws InvalidTagName
     */
    public function __construct(
        string $name,
        #[ORM\Column(type: 'string', length: 16, enumType: TagColour::class)]
        private TagColour $colour,
        #[ORM\Column(name: 'created_at', type: 'datetime_immutable')]
        private readonly \DateTimeImmutable $createdAt,
        #[ORM\Column(name: 'created_by', type: 'guid', nullable: true)]
        private readonly ?string $createdBy,
    ) {
        $this->id = Id::generate();
        $this->rename($name);
    }

    /**
     * The one rule for a name: trimmed, its spaces collapsed, never empty, at most MAX_NAME characters.
     *
     * @throws InvalidTagName
     */
    public static function cleanName(string $name): string
    {
        // Runs of spaces count as one, so "Urgent  client" cannot sit beside "Urgent client".
        $name = trim((string) preg_replace('/\s+/u', ' ', $name));
        if ('' === $name) {
            throw new InvalidTagName('A tag needs a name.');
        }
        if (mb_strlen($name) > self::MAX_NAME) {
            throw new InvalidTagName(\sprintf('A tag name is at most %d characters long.', self::MAX_NAME));
        }

        return $name;
    }

    /**
     * A name as its uniqueness sees it: case folded one character for one, so
     * the database refuses "Urgent" beside "URGENT" and the length stays.
     */
    public static function fold(string $name): string
    {
        return mb_convert_case($name, \MB_CASE_FOLD_SIMPLE);
    }

    /**
     * @throws InvalidTagName
     */
    public function rename(string $name): void
    {
        $this->name = self::cleanName($name);
        if (!$this->isDeleted()) {
            $this->liveName = self::fold($this->name);
        }
    }

    public function recolour(TagColour $colour): void
    {
        $this->colour = $colour;
    }

    /**
     * Trashing it again keeps the first date and who.
     */
    public function trash(?string $userId, \DateTimeImmutable $now): void
    {
        if ($this->isDeleted()) {
            return;
        }
        $this->deletedAt = $now;
        $this->deletedBy = $userId;
        $this->liveName = null;
    }

    /**
     * Takes it out of the trash under its name; restoring one that stands changes nothing.
     */
    public function restore(): void
    {
        $this->deletedAt = null;
        $this->deletedBy = null;
        $this->liveName = self::fold($this->name);
    }

    public function isDeleted(): bool
    {
        return $this->deletedAt instanceof \DateTimeImmutable;
    }

    public function id(): string
    {
        return $this->id;
    }

    public function name(): string
    {
        return $this->name;
    }

    public function colour(): TagColour
    {
        return $this->colour;
    }

    public function createdAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function createdBy(): ?string
    {
        return $this->createdBy;
    }

    public function deletedAt(): ?\DateTimeImmutable
    {
        return $this->deletedAt;
    }

    public function deletedBy(): ?string
    {
        return $this->deletedBy;
    }
}
