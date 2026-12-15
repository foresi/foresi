<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Contacts\Integration\Tags;

use Foresi\Contacts\Contract\Event\ContactKind;
use Foresi\Contacts\Contract\Event\ContactUpdated;
use Foresi\Party\Application\PartyAccess;
use Foresi\Party\Application\PartyNotAllowed;
use Foresi\Party\Application\PartyQuery;
use Foresi\Party\Domain\Party;
use Foresi\Shared\Contract\Event\EventRecorder;
use Foresi\Shared\Domain\Id;
use Foresi\Tags\Contract\TagAuditRoot;
use Foresi\Tags\Contract\TagTarget;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * The contacts carry the firm's tags (spec 36.18): the owners and members of the
 * firm, who read and change the address book, see and change them, an archived
 * contact's too; the application's own work, with nobody signed in, changes them
 * as it changes the contact. Each change is in the contact's history and names
 * the field "tags" in its contacts.contact.updated. A contact is archived, never
 * deleted, so its tags are never let go of.
 */
final readonly class ContactTagTarget implements TagTarget
{
    public const string KIND = 'contact';

    public function __construct(
        private PartyAccess $access,
        private PartyQuery $parties,
        private EventRecorder $events,
        private UrlGeneratorInterface $urls,
    ) {
    }

    public function kinds(): array
    {
        return [self::KIND];
    }

    public function kindLabel(string $kind): string
    {
        return 'contacts.tags.kind';
    }

    public function canSee(string $kind, string $id): bool
    {
        try {
            $this->access->denyUnlessStaff();
        } catch (PartyNotAllowed) {
            return false;
        }

        return $this->party($kind, $id) instanceof Party;
    }

    public function canTag(string $kind, string $id): bool
    {
        try {
            $this->access->denyUnlessMayChange();
        } catch (PartyNotAllowed) {
            return false;
        }

        return $this->party($kind, $id) instanceof Party;
    }

    public function label(string $kind, string $id): ?string
    {
        return $this->party($kind, $id)?->displayName();
    }

    public function url(string $kind, string $id): ?string
    {
        return $this->party($kind, $id) instanceof Party ? $this->urls->generate('app_contact_show', ['id' => $id]) : null;
    }

    public function auditRoot(string $kind, string $id): ?TagAuditRoot
    {
        return self::KIND === $kind ? new TagAuditRoot(Party::class, $id) : null;
    }

    public function tagsChanged(string $kind, string $id): void
    {
        $party = $this->party($kind, $id);
        if ($party instanceof Party) {
            $this->events->record(new ContactUpdated($party->id(), ContactKind::from($party->kind()->value), changed: [ContactUpdated::TAGS]));
        }
    }

    private function party(string $kind, string $id): ?Party
    {
        return self::KIND === $kind && Id::isValid($id) ? $this->parties->find($id) : null;
    }
}
