<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Privacy\Domain;

use Doctrine\ORM\Mapping as ORM;
use Foresi\Audit\Domain\Audited;
use Foresi\Shared\Contract\Privacy\NotPersonalData;
use Foresi\Shared\Contract\Privacy\PersonalData;
use Foresi\Shared\Contract\Privacy\PersonalDataKind;
use Foresi\Shared\Domain\Id;

/**
 * A request of a person about their data (ADR 0058): access, portability or
 * erasure, about a contact, a user or both, received on a day and due one
 * month later (GDPR Art. 12(3)), which the firm may extend by at most two
 * months with a reason. An owner handles it and closes it with a note.
 *
 * The request holds the ids of the person only; their name is read from the
 * contact and the user. Its export, a ZIP generated in the background, is kept
 * for EXPORT_DAYS days.
 */
#[ORM\Entity]
#[ORM\Table(name: 'privacy_request')]
#[ORM\Index(name: 'idx_privacy_request_state', columns: ['state', 'due_on'])]
#[ORM\Index(name: 'idx_privacy_request_export', columns: ['export_state', 'export_expires_at'])]
#[ORM\Index(name: 'idx_privacy_request_user', columns: ['user_id'])]
class PrivacyRequest implements Audited
{
    /** How long a ready export is kept. */
    public const int EXPORT_DAYS = 7;

    /** How long an export may stay generating before it may be started again. */
    public const int STALE_MINUTES = 60;

    public const int MAX_NOTE = 2000;

    #[ORM\Id]
    #[ORM\Column(type: 'guid')]
    private string $id;

    #[ORM\Column(name: 'due_on', type: 'date_immutable')]
    private \DateTimeImmutable $dueOn;

    #[ORM\Column(name: 'extension_months', type: 'smallint', options: ['default' => 0])]
    private int $extensionMonths = 0;

    #[ORM\Column(name: 'extension_reason', type: 'text', nullable: true)]
    #[PersonalData(PersonalDataKind::FreeText)]
    private ?string $extensionReason = null;

    #[ORM\Column(type: 'string', length: 16, enumType: RequestState::class)]
    #[NotPersonalData]
    private RequestState $state = RequestState::Open;

    #[ORM\Column(name: 'closing_note', type: 'text', nullable: true)]
    #[PersonalData(PersonalDataKind::FreeText)]
    private ?string $closingNote = null;

    #[ORM\Column(name: 'closed_at', type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $closedAt = null;

    #[ORM\Column(name: 'export_state', type: 'string', length: 16, enumType: ExportState::class, options: ['default' => 'none'])]
    #[NotPersonalData]
    private ExportState $exportState = ExportState::None;

    /** Where the ZIP is stored, below the exports directory. */
    #[ORM\Column(name: 'export_file_key', type: 'string', length: 255, nullable: true)]
    #[PersonalData(PersonalDataKind::File)]
    private ?string $exportFileKey = null;

    #[ORM\Column(name: 'export_started_at', type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $exportStartedAt = null;

    #[ORM\Column(name: 'export_ready_at', type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $exportReadyAt = null;

    #[ORM\Column(name: 'export_expires_at', type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $exportExpiresAt = null;

    #[ORM\Column(name: 'erased_at', type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $erasedAt = null;

    // The owner who confirmed the erasure.
    #[ORM\Column(name: 'erased_by', type: 'guid', nullable: true)]
    private ?string $erasedBy = null;

    // Whether the person filed it themselves, from their profile, rather than an owner recording it.
    #[ORM\Column(name: 'filed_by_person', type: 'boolean', options: ['default' => false])]
    private bool $filedByPerson = false;

    /** The export an owner reviewed and shared with the person (GDPR Art. 15(4)); a newer export is not shared until shared again. */
    #[ORM\Column(name: 'shared_file_key', type: 'string', length: 255, nullable: true)]
    #[PersonalData(PersonalDataKind::File)]
    private ?string $sharedFileKey = null;

    #[ORM\Column(name: 'shared_at', type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $sharedAt = null;

    // The owner who shared the export with the person.
    #[ORM\Column(name: 'shared_by', type: 'guid', nullable: true)]
    private ?string $sharedBy = null;

    /**
     * @throws RequestRuleBroken subject_required, received_in_future
     */
    public function __construct(
        #[ORM\Column(type: 'string', length: 16, enumType: RequestKind::class)]
        #[NotPersonalData]
        private RequestKind $kind,
        #[ORM\Column(name: 'party_id', type: 'guid', nullable: true)]
        private ?string $partyId,
        #[ORM\Column(name: 'user_id', type: 'guid', nullable: true)]
        private ?string $userId,
        #[ORM\Column(name: 'received_on', type: 'date_immutable')]
        private \DateTimeImmutable $receivedOn,
        // The owner who handles it: who recorded it, then who closed it.
        #[ORM\Column(name: 'handled_by', type: 'guid', nullable: true)]
        private ?string $handledBy,
        #[ORM\Column(name: 'created_at', type: 'datetime_immutable')]
        private \DateTimeImmutable $createdAt,
    ) {
        if (null === $partyId && null === $userId) {
            throw new RequestRuleBroken('subject_required', 'partyId', 'A request is about a contact, a user, or both.');
        }
        $this->receivedOn = $receivedOn->setTime(0, 0);
        if ($this->receivedOn > $createdAt) {
            throw new RequestRuleBroken('received_in_future', 'receivedOn', 'A request cannot be received after today.');
        }
        $this->id = Id::generate();
        $this->dueOn = Deadline::of($this->receivedOn);
    }

    /**
     * A request the person files themselves from their profile, received today:
     * an owner handles it as any other.
     *
     * @throws RequestRuleBroken subject_required
     */
    public static function filedBy(RequestKind $kind, ?string $partyId, string $userId, \DateTimeImmutable $now): self
    {
        $request = new self($kind, $partyId, $userId, $now, null, $now);
        $request->filedByPerson = true;

        return $request;
    }

    /**
     * Shares the ready export with the person, after an owner reviewed it
     * (GDPR Art. 15(4)): the person downloads it from their profile until it
     * expires or a new export replaces it.
     *
     * @throws RequestRuleBroken export_not_ready, no_user
     */
    public function shareExport(string $by, \DateTimeImmutable $now): void
    {
        if (ExportState::Ready !== $this->exportState || null === $this->exportFileKey) {
            throw new RequestRuleBroken('export_not_ready', null, 'Only a ready export can be shared.');
        }
        if (null === $this->userId) {
            throw new RequestRuleBroken('no_user', 'userId', 'The person has no user to download the export with: hand it over another way.');
        }
        $this->sharedFileKey = $this->exportFileKey;
        $this->sharedAt = $now;
        $this->sharedBy = $by;
    }

    /**
     * Whether the person may download the export now: the one shared with them is still the ready one.
     */
    public function isExportShared(): bool
    {
        return ExportState::Ready === $this->exportState && null !== $this->sharedFileKey && $this->sharedFileKey === $this->exportFileKey;
    }

    public function isFiledByPerson(): bool
    {
        return $this->filedByPerson;
    }

    public function sharedAt(): ?\DateTimeImmutable
    {
        return $this->isExportShared() ? $this->sharedAt : null;
    }

    public function sharedBy(): ?string
    {
        return $this->isExportShared() ? $this->sharedBy : null;
    }

    /**
     * Extends the deadline by more months (GDPR Art. 12(3)): in all at most
     * Deadline::MAX_EXTENSION, with the reason the person is told.
     *
     * @throws RequestRuleBroken closed, extension_months, extension_too_long, extension_reason_required
     */
    public function extend(int $months, string $reason): void
    {
        $this->assertOpen();
        if ($months < 1) {
            throw new RequestRuleBroken('extension_months', 'months', 'Extend the deadline by one or two months.');
        }
        if ($this->extensionMonths + $months > Deadline::MAX_EXTENSION) {
            throw new RequestRuleBroken('extension_too_long', 'months', \sprintf('The deadline may be extended by at most %d months in all.', Deadline::MAX_EXTENSION));
        }
        $reason = trim($reason);
        if ('' === $reason) {
            throw new RequestRuleBroken('extension_reason_required', 'reason', 'Say why the deadline is extended: the person is told.');
        }
        $this->extensionMonths += $months;
        $this->extensionReason = mb_substr(null === $this->extensionReason ? $reason : $this->extensionReason."\n".$reason, 0, self::MAX_NOTE);
        $this->dueOn = Deadline::of($this->receivedOn, $this->extensionMonths);
    }

    /**
     * @throws RequestRuleBroken closed
     */
    public function close(?string $note, ?string $by, \DateTimeImmutable $now): void
    {
        $this->assertOpen();
        $note = null === $note ? '' : trim($note);
        $this->closingNote = '' === $note ? null : mb_substr($note, 0, self::MAX_NOTE);
        $this->handledBy = $by ?? $this->handledBy;
        $this->closedAt = $now;
        $this->state = RequestState::Closed;
    }

    /**
     * Asks for a new export; the one that is ready stays until the new one replaces it.
     *
     * @throws RequestRuleBroken closed, export_generating
     */
    public function startExport(\DateTimeImmutable $now): void
    {
        $this->assertOpen();
        if ($this->isGenerating($now)) {
            throw new RequestRuleBroken('export_generating', null, 'The export is being generated. Wait until it is ready.');
        }
        $this->exportState = ExportState::Generating;
        $this->exportStartedAt = $now;
    }

    /**
     * Whether an export is being generated and not given up on yet.
     */
    public function isGenerating(\DateTimeImmutable $now): bool
    {
        return ExportState::Generating === $this->exportState
            && $this->exportStartedAt instanceof \DateTimeImmutable
            && $this->exportStartedAt > $now->modify(\sprintf('-%d minutes', self::STALE_MINUTES));
    }

    /**
     * The export is stored under the key; the one it replaces is the caller's to delete.
     */
    public function exportReady(string $fileKey, \DateTimeImmutable $now): void
    {
        $this->exportState = ExportState::Ready;
        if ($fileKey !== $this->exportFileKey) {
            $this->sharedFileKey = null;
        }
        $this->exportFileKey = $fileKey;
        $this->exportReadyAt = $now;
        $this->exportExpiresAt = $now->modify(\sprintf('+%d days', self::EXPORT_DAYS));
    }

    /**
     * The export could not be generated; one that was ready before stays ready.
     */
    public function exportFailed(): void
    {
        $this->exportState = null === $this->exportFileKey ? ExportState::Failed : ExportState::Ready;
        if (ExportState::Ready === $this->exportState) {
            return;
        }
        $this->exportReadyAt = null;
        $this->exportExpiresAt = null;
    }

    /**
     * The stored export expired and its file was removed.
     */
    public function exportExpired(): void
    {
        $this->exportState = ExportState::None;
        $this->exportFileKey = null;
        $this->sharedFileKey = null;
        $this->exportReadyAt = null;
        $this->exportExpiresAt = null;
    }

    /**
     * Whether the person's data may be erased now: an open request for
     * erasure that has not been carried out.
     *
     * @throws RequestRuleBroken closed, not_an_erasure, already_erased
     */
    public function assertErasable(): void
    {
        $this->assertOpen();
        if (RequestKind::Erasure !== $this->kind) {
            throw new RequestRuleBroken('not_an_erasure', null, 'Only a request for erasure erases the person\'s data.');
        }
        if ($this->erasedAt instanceof \DateTimeImmutable) {
            throw new RequestRuleBroken('already_erased', null, 'The person\'s data was erased already.');
        }
    }

    /**
     * The person's data was erased, as the owner confirmed. The request stays
     * open until the owner closes it with the answer to the person.
     *
     * @throws RequestRuleBroken closed, not_an_erasure, already_erased
     */
    public function erased(?string $by, \DateTimeImmutable $now): void
    {
        $this->assertErasable();
        $this->erasedAt = $now;
        $this->erasedBy = $by;
        $this->handledBy = $by ?? $this->handledBy;
    }

    public function erasedAt(): ?\DateTimeImmutable
    {
        return $this->erasedAt;
    }

    public function erasedBy(): ?string
    {
        return $this->erasedBy;
    }

    public function isOverdue(\DateTimeImmutable $today): bool
    {
        return RequestState::Open === $this->state && $this->dueOn < $today->setTime(0, 0);
    }

    private function assertOpen(): void
    {
        if (RequestState::Closed === $this->state) {
            throw new RequestRuleBroken('closed', null, 'The request is closed.');
        }
    }

    public function id(): string
    {
        return $this->id;
    }

    public function kind(): RequestKind
    {
        return $this->kind;
    }

    public function partyId(): ?string
    {
        return $this->partyId;
    }

    public function userId(): ?string
    {
        return $this->userId;
    }

    public function receivedOn(): \DateTimeImmutable
    {
        return $this->receivedOn;
    }

    public function dueOn(): \DateTimeImmutable
    {
        return $this->dueOn;
    }

    public function extensionMonths(): int
    {
        return $this->extensionMonths;
    }

    public function extensionReason(): ?string
    {
        return $this->extensionReason;
    }

    public function state(): RequestState
    {
        return $this->state;
    }

    public function isOpen(): bool
    {
        return RequestState::Open === $this->state;
    }

    public function closingNote(): ?string
    {
        return $this->closingNote;
    }

    public function closedAt(): ?\DateTimeImmutable
    {
        return $this->closedAt;
    }

    public function handledBy(): ?string
    {
        return $this->handledBy;
    }

    public function createdAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function exportState(): ExportState
    {
        return $this->exportState;
    }

    public function exportFileKey(): ?string
    {
        return $this->exportFileKey;
    }

    public function exportStartedAt(): ?\DateTimeImmutable
    {
        return $this->exportStartedAt;
    }

    public function exportReadyAt(): ?\DateTimeImmutable
    {
        return $this->exportReadyAt;
    }

    public function exportExpiresAt(): ?\DateTimeImmutable
    {
        return $this->exportExpiresAt;
    }
}
