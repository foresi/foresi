<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Contacts\Integration\Tags;

use Foresi\Contacts\Application\Contact\ContactWrites;
use Foresi\Contacts\Application\Contact\CreateContactInput;
use Foresi\Contacts\Application\Contact\UpdateContactInput;
use Foresi\Contacts\Integration\Tags\ContactTagTarget;
use Foresi\Identity\Domain\Role;
use Foresi\Party\Domain\Party;
use Foresi\Shared\Contract\Refused;
use Foresi\Shared\Domain\Id;
use Foresi\Tags\Contract\TagAuditRoot;
use Foresi\Tests\Shared\Support\ScreenAddress;
use Foresi\Tests\Support\Rebuilt;

/**
 * Contacts as records the Tags module tags (spec 36.18): who sees and tags a contact,
 * what it is called and where it is, whose history a tag goes to, and the
 * contacts.contact.updated a change of its tags records.
 */
final class ContactTagTargetTest extends ContactTagsTestCase
{
    public function testTheStaffSeeAndTagAContactAndAGuestDoesNot(): void
    {
        $contact = $this->contact('Petra Example');
        $guest = $this->browser->fixtures->user('guest@example.com');
        $this->browser->fixtures->join($guest, Role::Guest);

        self::assertTrue($this->as(fn (): bool => $this->target()->canSee(ContactTagTarget::KIND, $contact)));
        self::assertTrue($this->as(fn (): bool => $this->target()->canTag(ContactTagTarget::KIND, $contact)));
        self::assertFalse($this->as(fn (): bool => $this->target()->canSee(ContactTagTarget::KIND, $contact), $guest));
        self::assertFalse($this->as(fn (): bool => $this->target()->canTag(ContactTagTarget::KIND, $contact), $guest));
        // The application's own work, such as an import, tags as it changes the contact; nobody sees there.
        self::assertTrue($this->target()->canTag(ContactTagTarget::KIND, $contact));
        self::assertFalse($this->target()->canSee(ContactTagTarget::KIND, $contact));
    }

    public function testAContactIsNamedAndFoundAndItsTagsGoToItsHistory(): void
    {
        $contact = $this->contact('Petra Example');

        self::assertSame(['contact'], $this->target()->kinds());
        self::assertSame('Petra Example', $this->target()->label(ContactTagTarget::KIND, $contact));
        self::assertSame(ScreenAddress::of('/contacts/'.$contact), $this->target()->url(ContactTagTarget::KIND, $contact));
        self::assertEquals(new TagAuditRoot(Party::class, $contact), $this->target()->auditRoot(ContactTagTarget::KIND, $contact));
    }

    public function testAnotherKindOrAnUnknownIdIsNoContact(): void
    {
        $contact = $this->contact('Petra Example');
        $unknown = Id::generate();

        self::assertNull($this->target()->label('task', $contact));
        self::assertNull($this->target()->url('task', $contact));
        self::assertNull($this->target()->auditRoot('task', $contact));
        self::assertNull($this->target()->label(ContactTagTarget::KIND, $unknown));
        self::assertFalse($this->as(fn (): bool => $this->target()->canTag(ContactTagTarget::KIND, $unknown)));
        self::assertFalse($this->as(fn (): bool => $this->target()->canSee(ContactTagTarget::KIND, 'not-an-id')));
    }

    public function testAChangeOfItsTagsRecordsContactUpdatedNamingTags(): void
    {
        $contact = $this->contact('Petra Example');
        $vip = $this->tag('VIP');

        $this->tagContact($contact, [$vip]);
        $this->tagContact($contact, [$vip]);

        self::assertSame([['contact_id' => $contact, 'kind' => 'person', 'custom_fields' => [], 'changed' => ['tags']]], $this->updated($contact), 'Once: setting the same tags again changes nothing.');
        self::assertSame(['VIP'], array_column($this->tags()->on($contact), 'name'));
    }

    public function testThePortGivesTheTagsOfManyContactsAndWhatTheirPageOffers(): void
    {
        $vip = $this->tag('VIP', 'amber');
        $partner = $this->tag('Partner');
        $petra = $this->contact('Petra Example');
        $jan = $this->contact('Jan Example');
        $this->tagContact($petra, [$vip]);
        $this->tagContact($jan, [$vip, $partner]);

        $of = $this->tags()->of([$petra, $jan]);
        self::assertSame(['VIP'], array_column($of[$petra] ?? [], 'name'));
        self::assertSame(['Partner', 'VIP'], array_column($of[$jan] ?? [], 'name'));
        self::assertSame(['id' => $vip, 'name' => 'VIP', 'colour' => 'amber'], $this->tags()->all()[1]);

        $panel = $this->as(fn (): array => $this->tags()->panel($petra, '/contacts'));
        self::assertIsArray($panel['options']);
        self::assertSame(['value' => $vip, 'label' => 'VIP', 'tone' => 'amber'], $panel['options'][1]);
        self::assertSame([true, true, '/contacts'], [$panel['canTag'], $panel['canCreate'], $panel['return']]);
    }

    public function testWithoutTheTagsModuleAWriteThatNamesTagsIsRefused(): void
    {
        $writes = Rebuilt::with(self::getContainer()->get(ContactWrites::class), 'tags', null);
        $contact = $this->as(static fn (): string => $writes->create(new CreateContactInput('person', 'Petra Example', 'Example Street 1', 'Example City', '100 00', 'CZ')));
        $this->as(static fn (): string => $writes->update(new UpdateContactInput($contact, displayName: 'Petra Example-Novak')));
        $this->em->clear();
        self::assertSame('Petra Example-Novak', $this->em->find(Party::class, $contact)?->displayName());

        foreach ([
            static fn () => $writes->create(new CreateContactInput('person', 'Jan Example', 'Example Street 1', 'Example City', '100 00', 'CZ', tags: ['VIP'])),
            static fn () => $writes->create(new CreateContactInput('person', 'Jan Example', 'Example Street 1', 'Example City', '100 00', 'CZ', tagIds: [])),
            static fn () => $writes->update(new UpdateContactInput($contact, addTags: ['VIP'])),
            static fn () => $writes->update(new UpdateContactInput($contact, removeTags: ['VIP'])),
        ] as $write) {
            try {
                $this->as($write);
                self::fail('A write naming tags was taken without the Tags module.');
            } catch (Refused $refused) {
                self::assertSame('tags_unavailable', $refused->reason());
            }
        }
    }

    private function target(): ContactTagTarget
    {
        return self::getContainer()->get(ContactTagTarget::class);
    }
}
