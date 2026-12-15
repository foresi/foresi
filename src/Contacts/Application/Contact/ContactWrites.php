<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Contacts\Application\Contact;

use Foresi\Contacts\Application\ArchiveParty;
use Foresi\Contacts\Application\ContactTags;
use Foresi\Contacts\Application\CreateParty;
use Foresi\Contacts\Application\LinkContactPerson;
use Foresi\Contacts\Application\UnlinkContactPerson;
use Foresi\Contacts\Application\UpdateParty;
use Foresi\Party\Application\DuplicateFinder;
use Foresi\Party\Application\DuplicateMatch;
use Foresi\Party\Application\PartyAccess;
use Foresi\Party\Application\PartyDetails;
use Foresi\Party\Application\PartyDraft;
use Foresi\Party\Application\PartyInput;
use Foresi\Party\Application\PartyNotAllowed;
use Foresi\Party\Application\PartyRefused;
use Foresi\Party\Application\PartyRules;
use Foresi\Party\Application\Query\ContactDetails;
use Foresi\Party\Application\UnknownParty;
use Foresi\Party\Domain\Party;
use Foresi\Party\Domain\PartyRole;
use Foresi\Party\Domain\RegistrationNumber;
use Foresi\Shared\Application\Field\FieldRefused;
use Foresi\Shared\Application\TransactionalWork;
use Foresi\Shared\Contract\Operation\Omitted;
use Foresi\Shared\Contract\Refused;

/**
 * The contact writes of the API and MCP (ADR 0032): each input goes through the
 * rules the screens use, a registration number or VAT id the organisation has
 * already is refused as a duplicate, and the use cases decide who may write.
 * Every method answers the id of the contact to read back. Its tags (spec 36.18),
 * where the Tags module is installed, are written in the same unit of work, by ids,
 * by names or by adding and removing some (D6); their change records its own
 * contacts.contact.updated naming "tags".
 */
final readonly class ContactWrites
{
    public function __construct(
        private PartyAccess $access,
        private ContactDetails $contacts,
        private PartyDetails $details,
        private PartyRules $rules,
        private DuplicateFinder $duplicates,
        private CreateParty $create,
        private UpdateParty $update,
        private ArchiveParty $archive,
        private LinkContactPerson $link,
        private UnlinkContactPerson $unlink,
        private TransactionalWork $transaction,
        private ?ContactTags $tags = null,
    ) {
    }

    /**
     * @param array<string, mixed>|null $customFields by key, as CustomFieldPayload::read() gives them; null when the caller offers none
     *
     * @throws PartyNotAllowed
     * @throws PartyRefused
     * @throws FieldRefused    nothing is stored
     * @throws Refused         of the Tags module, nothing is stored
     */
    public function create(CreateContactInput $input, ?array $customFields = null): string
    {
        // Asked first, so a guest learns nothing from a refusal of the rules or a duplicate.
        $this->access->denyUnlessMayChange();
        $parsed = $this->rules->parse(new PartyDraft(
            $input->kind,
            trim($input->displayName),
            strtoupper(trim($input->registrationCountry ?? $input->countryCode)),
            trim($input->registrationNumber),
            trim($input->vatId),
            trim($input->email),
            trim($input->phone),
            trim($input->mobile),
            trim($input->website),
            $input->roles,
            trim($input->street),
            trim($input->city),
            trim($input->postalCode),
            strtoupper(trim($input->countryCode)),
            trim($input->privateNote),
        ))->orRefuse();
        $this->refuseDuplicates($parsed, null);

        return $this->transaction->run(function () use ($parsed, $customFields, $input): string {
            $id = $this->create->createFrom(null === $customFields ? $parsed : $parsed->withCustomFields($customFields))->id();
            $this->changeTags($id, $input->tagIds, $input->tags, new Omitted(), new Omitted());

            return $id;
        });
    }

    /**
     * @param array<string, mixed>|null $customFields the custom fields to change by key, as CustomFieldPayload::read() gives them; null to keep them
     *
     * @throws PartyNotAllowed
     * @throws UnknownParty
     * @throws PartyRefused
     * @throws FieldRefused    nothing is stored
     * @throws Refused         of the Tags module, nothing is stored
     */
    public function update(UpdateContactInput $input, ?array $customFields = null): string
    {
        $party = $this->contacts->party($input->contactId);
        $address = $this->details->billingAddress($party)?->address();
        $number = $party->registrationNumber();
        $countryCode = $this->upper($this->given($input->countryCode, $address->countryCode ?? ''));
        $registrationNumber = $this->given($input->registrationNumber, $number?->toString() ?? '');
        // A number given without its country, or a country cleared, takes the country of the billing address.
        $registrationCountry = match (true) {
            null === $input->registrationCountry => $countryCode,
            !$input->registrationCountry instanceof Omitted => $this->upper($input->registrationCountry),
            $number instanceof RegistrationNumber && $number->toString() === $registrationNumber => $number->countryCode,
            default => $countryCode,
        };
        $parsed = $this->rules->parse(new PartyDraft(
            $party->kind()->value,
            $this->given($input->displayName, $party->displayName()),
            $registrationCountry,
            $registrationNumber,
            $this->given($input->vatId, $party->vatId()?->toString() ?? ''),
            $this->given($input->email, $this->details->generalEmail($party)?->address() ?? ''),
            $this->given($input->phone, $party->phone()),
            $this->given($input->mobile, $party->mobile()),
            $this->given($input->website, $party->website()),
            $input->roles instanceof Omitted ? array_map(static fn (PartyRole $role): string => $role->value, $party->roles()) : $input->roles,
            $this->given($input->street, $address->street ?? ''),
            $this->given($input->city, $address->city ?? ''),
            $this->given($input->postalCode, $address->postalCode ?? ''),
            $countryCode,
            $this->given($input->privateNote, $party->privateNote()),
        ))->orRefuse();
        if (!$this->sameIdentifiers($party, $parsed)) {
            $this->refuseDuplicates($parsed, $party->id());
        }
        $this->transaction->run(function () use ($party, $parsed, $customFields, $input): void {
            $this->update->update($party, null === $customFields ? $parsed : $parsed->withCustomFields($customFields));
            $this->changeTags($party->id(), $input->tagIds, $input->tags, $input->addTags, $input->removeTags);
        });

        return $party->id();
    }

    /**
     * @throws PartyNotAllowed
     * @throws UnknownParty
     */
    public function archive(ArchiveContactInput $input): string
    {
        $party = $this->contacts->party($input->contactId);
        $this->archive->archive([$party]);

        return $party->id();
    }

    /**
     * @throws PartyNotAllowed
     * @throws UnknownParty
     */
    public function restore(RestoreContactInput $input): string
    {
        $party = $this->contacts->party($input->contactId);
        $this->archive->restore([$party]);

        return $party->id();
    }

    /**
     * @throws PartyNotAllowed
     * @throws UnknownParty
     * @throws PartyRefused
     */
    public function linkPerson(LinkContactPersonInput $input): string
    {
        $company = $this->contacts->party($input->contactId);
        $this->link->link($company, $this->contacts->party($input->personId), trim($input->position), $input->primary);

        return $company->id();
    }

    /**
     * @throws PartyNotAllowed
     * @throws UnknownParty
     * @throws PartyRefused
     */
    public function unlinkPerson(UnlinkContactPersonInput $input): string
    {
        $company = $this->contacts->party($input->contactId);
        $this->unlink->unlink($company, $this->contacts->party($input->personId));

        return $company->id();
    }

    /**
     * A write of a contact's tags (spec 36.18, D6), when it names any.
     *
     * @param list<string>|Omitted $ids
     * @param list<string>|Omitted $names
     * @param list<string>|Omitted $add
     * @param list<string>|Omitted $remove
     *
     * @throws PartyRefused tags_unavailable, where the Tags module is not installed
     * @throws Refused      of the Tags module
     */
    private function changeTags(string $contactId, array|Omitted $ids, array|Omitted $names, array|Omitted $add, array|Omitted $remove): void
    {
        $add = $add instanceof Omitted ? [] : $add;
        $remove = $remove instanceof Omitted ? [] : $remove;
        if ($ids instanceof Omitted && $names instanceof Omitted && [] === $add && [] === $remove) {
            return;
        }
        $tags = $this->tags ?? throw new PartyRefused(PartyRefused::TAGS_UNAVAILABLE, 'tags');
        $current = array_map(static fn (array $tag): string => $tag['id'], $tags->of([$contactId])[$contactId] ?? []);
        $tags->set($contactId, $tags->changed($current, $ids instanceof Omitted ? null : $ids, $names instanceof Omitted ? null : $names, $add, $remove));
    }

    /**
     * @throws PartyRefused
     */
    private function refuseDuplicates(PartyInput $input, ?string $self): void
    {
        // The finder answers nothing for an input without identifiers, and one match per contact.
        $matches = $this->duplicates->find($input->registrationNumber, $input->vatId, true, $self);
        if ([] === $matches) {
            return;
        }
        $field = array_any($matches, static fn (DuplicateMatch $match): bool => $match->sameRegistrationNumber) ? 'registrationNumber' : 'vatId';

        throw new PartyRefused(PartyRefused::DUPLICATE, $field, array_map(static fn (DuplicateMatch $match): string => $match->partyId, $matches));
    }

    private function sameIdentifiers(Party $party, PartyInput $input): bool
    {
        $number = $party->registrationNumber();

        return $number?->countryCode === $input->registrationNumber?->countryCode
            && $number?->normalised() === $input->registrationNumber?->normalised()
            && $party->vatId()?->toString() === $input->vatId?->toString();
    }

    /**
     * The value sent, trimmed; the stored one when left out, nothing when cleared.
     */
    private function given(string|Omitted|null $sent, string $stored): string
    {
        return match (true) {
            null === $sent => '',
            $sent instanceof Omitted => $stored,
            default => trim($sent),
        };
    }

    private function upper(string $value): string
    {
        return strtoupper(trim($value));
    }
}
