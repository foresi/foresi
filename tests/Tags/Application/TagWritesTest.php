<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Tags\Application;

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Foresi\Audit\Domain\AuditAction;
use Foresi\Audit\Domain\AuditEntry;
use Foresi\Shared\Contract\RefusalKind;
use Foresi\Tags\Application\Api\MergeTagsInput;
use Foresi\Tags\Application\Api\RestoreTagInput;
use Foresi\Tags\Application\Api\TrashTagInput;
use Foresi\Tags\Application\Api\UpdateTagInput;
use Foresi\Tags\Application\MergedTags;
use Foresi\Tags\Application\TagsRefused;
use Foresi\Tags\Application\TagSummary;
use Foresi\Tags\Domain\Tag;
use Foresi\Tags\Domain\TagColour;
use Foresi\Tags\Domain\TagLink;
use Foresi\Tests\Tags\Fixtures\FixtureNote;
use Foresi\Tests\Tags\Support\TagsTestCase;

final class TagWritesTest extends TagsTestCase
{
    private const string NOTE_A = '0193a000-0000-7000-8000-00000000000a';
    private const string NOTE_B = '0193a000-0000-7000-8000-00000000000b';
    private const string NOTE_C = '0193a000-0000-7000-8000-00000000000c';

    public function testATagIsCreatedWithItsCleanNameAndTheNextFreeColour(): void
    {
        $urgent = $this->tag("  Urgent \t client ");
        $vip = $this->tag('VIP');
        $red = $this->tag('Late', 'red');

        self::assertSame('Urgent client', $urgent->name());
        self::assertSame(TagColour::Blue, $urgent->colour());
        self::assertSame(TagColour::Green, $vip->colour());
        self::assertSame(TagColour::Red, $red->colour());
        self::assertSame($this->owner->user()->id(), $urgent->createdBy());
        self::assertEquals(new \DateTimeImmutable('2026-12-13 10:00:00'), $urgent->createdAt());
    }

    public function testANameIsRequiredShortAndFree(): void
    {
        $this->tag('Urgent');

        $this->assertRefused(fn (): Tag => $this->tag('   '), 'name_required', RefusalKind::Invalid, 'name');
        $this->assertRefused(fn (): Tag => $this->tag(str_repeat('x', 61)), 'name_too_long', RefusalKind::Invalid, 'name');
        self::assertSame(str_repeat('x', 60), $this->tag(str_repeat('x', 60))->name());
        self::assertSame(str_repeat('ž', 60), $this->tag(str_repeat('ž', 60))->name(), 'A name is counted in characters, not bytes.');
        $this->assertRefused(fn (): Tag => $this->tag('blue', 'navy'), 'colour_unknown', RefusalKind::Invalid, 'colour');
    }

    public function testANameTakenInAnyCaseIsRefusedWithTheTagThatHasIt(): void
    {
        $urgent = $this->tag('Urgent');

        $refusal = $this->assertRefused(fn (): Tag => $this->tag('URGENT'), 'name_taken', RefusalKind::Conflict, 'name');
        self::assertSame(['existing_id' => $urgent->id()], $refusal->details());
    }

    public function testAGuestOrAMemberlessCallerCannotManageTags(): void
    {
        $urgent = $this->tag('Urgent');
        $this->signIn($this->guest);

        $this->assertRefused(fn (): Tag => $this->tag('VIP'), 'forbidden', RefusalKind::Forbidden, null);
        $this->assertRefused(fn (): Tag => $this->writes()->trash(new TrashTagInput($urgent->id())), 'forbidden', RefusalKind::Forbidden, null);
        $this->assertRefused(fn (): Tag => $this->writes()->restore(new RestoreTagInput($urgent->id())), 'forbidden', RefusalKind::Forbidden, null);
        $this->assertRefused(fn (): array => $this->reads()->list(), 'forbidden', RefusalKind::Forbidden, null);
        $this->assertRefused(fn (): array => $this->reads()->everything(), 'forbidden', RefusalKind::Forbidden, null);
        $this->assertRefused(fn (): TagSummary => $this->reads()->one($urgent->id()), 'forbidden', RefusalKind::Forbidden, null);
    }

    public function testAMemberManagesTags(): void
    {
        $this->signIn($this->member);

        self::assertSame('Urgent', $this->tag('Urgent')->name());
    }

    public function testATagIsRenamedAndRecolouredButNotOntoAnotherTagsName(): void
    {
        $urgent = $this->tag('Urgent');
        $this->tag('VIP');

        $renamed = $this->writes()->update(new UpdateTagInput($urgent->id(), name: ' Very urgent ', colour: 'pink'));
        self::assertSame('Very urgent', $renamed->name());
        self::assertSame(TagColour::Pink, $renamed->colour());

        $same = $this->writes()->update(new UpdateTagInput($urgent->id(), name: 'VERY URGENT'));
        self::assertSame('VERY URGENT', $same->name(), 'A tag may change the case of its own name.');

        $this->assertRefused(fn (): Tag => $this->writes()->update(new UpdateTagInput($urgent->id(), name: 'vip')), 'name_taken', RefusalKind::Conflict, 'name');
        $this->assertRefused(fn (): Tag => $this->writes()->update(new UpdateTagInput($urgent->id(), name: '')), 'name_required', RefusalKind::Invalid, 'name');
        $this->assertRefused(fn (): Tag => $this->writes()->update(new UpdateTagInput($urgent->id(), colour: 'navy')), 'colour_unknown', RefusalKind::Invalid, 'colour');
        $this->assertRefused(fn (): Tag => $this->writes()->update(new UpdateTagInput('0193a000-0000-7000-8000-0000000000ff', name: 'X')), 'not_found', RefusalKind::NotFound, null);
        $this->assertRefused(fn (): Tag => $this->writes()->update(new UpdateTagInput('nope', name: 'X')), 'not_found', RefusalKind::NotFound, null);
    }

    public function testATrashedTagIsNotChangedUntilItIsRestored(): void
    {
        $urgent = $this->tag('Urgent');
        $this->writes()->trash(new TrashTagInput($urgent->id()));

        $this->assertRefused(fn (): Tag => $this->writes()->update(new UpdateTagInput($urgent->id(), name: 'X')), 'trashed', RefusalKind::Conflict, null);
        $this->assertRefused(fn (): MergedTags => $this->writes()->merge(new MergeTagsInput($urgent->id(), [$this->tag('VIP')->id()])), 'trashed', RefusalKind::Conflict, null);
    }

    public function testTrashKeepsTheTagsLinksAndHidesThemUntilARestore(): void
    {
        $urgent = $this->tag('Urgent');
        $vip = $this->tag('VIP');
        $this->tagNote(self::NOTE_A, [$urgent, $vip]);
        $this->clock->modify('+1 hour');

        $trashed = $this->writes()->trash(new TrashTagInput($urgent->id()));

        self::assertTrue($trashed->isDeleted());
        self::assertEquals(new \DateTimeImmutable('2026-12-13 11:00:00'), $trashed->deletedAt());
        self::assertSame($this->owner->user()->id(), $trashed->deletedBy());
        self::assertSame(['VIP'], $this->namesOn(self::NOTE_A));
        self::assertSame(['Olivia Owner'], array_map(static fn (TagSummary $tag): ?string => $tag->deletedByName, $this->reads()->list(trashed: true)));
        self::assertSame([null, 'Olivia Owner'], array_map(static fn (TagSummary $tag): ?string => $tag->deletedByName, $this->reads()->everything()));
        $this->clock->modify('+1 hour');
        $this->signIn($this->member);
        self::assertSame('Urgent', $this->writes()->trash(new TrashTagInput($urgent->id()))->name(), 'Trashing twice changes nothing.');
        self::assertEquals(new \DateTimeImmutable('2026-12-13 11:00:00'), $trashed->deletedAt());
        self::assertSame($this->owner->user()->id(), $trashed->deletedBy());
        $this->signIn($this->owner);

        $restored = $this->writes()->restore(new RestoreTagInput($urgent->id()));

        self::assertFalse($restored->isDeleted());
        self::assertNull($restored->deletedBy());
        self::assertSame(['Urgent', 'VIP'], $this->sorted($this->namesOn(self::NOTE_A)));
        self::assertFalse($this->writes()->restore(new RestoreTagInput($urgent->id()))->isDeleted(), 'Restoring a live tag changes nothing.');
    }

    public function testATrashedTagFreesItsNameAndIsNotRestoredOverANewTag(): void
    {
        $urgent = $this->tag('Urgent');
        $this->writes()->trash(new TrashTagInput($urgent->id()));
        $again = $this->tag('urgent');

        $refusal = $this->assertRefused(fn (): Tag => $this->writes()->restore(new RestoreTagInput($urgent->id())), 'name_taken', RefusalKind::Conflict, null);
        self::assertSame(['existing_id' => $again->id()], $refusal->details());
        $this->assertRefused(fn (): Tag => $this->writes()->restore(new RestoreTagInput('0193a000-0000-7000-8000-0000000000ff')), 'not_found', RefusalKind::NotFound, null);
        $this->assertRefused(fn (): Tag => $this->writes()->trash(new TrashTagInput('nope')), 'not_found', RefusalKind::NotFound, null);
    }

    public function testMergeMovesEveryRecordOntoTheTagThatStaysOnceAndDeletesTheOthers(): void
    {
        $client = $this->tag('Client');
        $customer = $this->tag('Customer');
        $buyer = $this->tag('Buyer');
        $vip = $this->tag('VIP');
        $this->tagNote(self::NOTE_A, [$client, $customer]);
        $this->tagNote(self::NOTE_B, [$customer, $vip]);
        $this->tagNote(self::NOTE_C, [$buyer]);
        $this->notes()->changed = [];

        $merged = $this->writes()->merge(new MergeTagsInput($client->id(), [$customer->id(), $buyer->id()]));

        self::assertSame($client, $merged->tag);
        self::assertSame(2, $merged->merged);
        self::assertSame(3, $merged->records);
        self::assertSame(['Client'], $this->namesOn(self::NOTE_A));
        self::assertSame(['Client', 'VIP'], $this->sorted($this->namesOn(self::NOTE_B)));
        self::assertSame(['Client'], $this->namesOn(self::NOTE_C));
        self::assertSame([self::NOTE_A, self::NOTE_B, self::NOTE_C], $this->sorted($this->notes()->changed));
        self::assertSame(['Client', 'VIP'], $this->sorted(array_map(static fn (TagSummary $tag): string => $tag->name, $this->reads()->list())));
        self::assertSame([], $this->reads()->list(trashed: true), 'Merged tags are gone, not in the trash.');
        self::assertSame(3, $this->reads()->one($client->id())->total());
    }

    public function testMergeRefusesItselfNothingAndUnknownTags(): void
    {
        $client = $this->tag('Client');
        $gone = $this->tag('Gone');
        $this->writes()->trash(new TrashTagInput($gone->id()));

        $this->assertRefused(fn (): MergedTags => $this->writes()->merge(new MergeTagsInput($client->id(), [$client->id()])), 'merge_into_itself', RefusalKind::Invalid, 'mergedTagIds');
        $this->assertRefused(fn (): MergedTags => $this->writes()->merge(new MergeTagsInput($client->id(), [])), 'merged_tags_required', RefusalKind::Invalid, 'mergedTagIds');
        $refusal = $this->assertRefused(fn (): MergedTags => $this->writes()->merge(new MergeTagsInput($client->id(), [$gone->id()])), 'tag_not_found', RefusalKind::Invalid, 'mergedTagIds');
        self::assertSame(['tag_id' => $gone->id()], $refusal->details());
        $this->assertRefused(fn (): MergedTags => $this->writes()->merge(new MergeTagsInput($client->id(), ['nope'])), 'tag_not_found', RefusalKind::Invalid, 'mergedTagIds');
    }

    public function testEveryLinkAddedOrRemovedIsInTheHistoryOfItsRecord(): void
    {
        $client = $this->tag('Client');
        $customer = $this->tag('Customer');
        $this->tagNote(self::NOTE_A, [$customer]);
        $this->em->clear();
        $this->writes()->merge(new MergeTagsInput($client->id(), [$customer->id()]));

        $entries = $this->em->getRepository(AuditEntry::class)->findBy(['entityClass' => TagLink::class], ['occurredAt' => 'ASC']);

        self::assertCount(3, $entries);
        foreach ($entries as $entry) {
            self::assertSame(FixtureNote::class, $entry->rootClass());
            self::assertSame(self::NOTE_A, $entry->rootId());
        }
        self::assertSame([AuditAction::Created, AuditAction::Deleted, AuditAction::Created], array_map(static fn (AuditEntry $entry): AuditAction => $entry->action(), $entries));
    }

    public function testTheDatabaseKeepsANameUniqueWhateverItsCase(): void
    {
        $this->tag('Urgent');
        $this->em->persist(new Tag('URGENT', TagColour::Red, new \DateTimeImmutable(), null));

        $this->expectException(UniqueConstraintViolationException::class);
        $this->em->flush();
    }

    public function testAMergeKeepsTheLinksOfAKindNoModuleServesAnyMore(): void
    {
        $client = $this->tag('Client');
        $customer = $this->tag('Customer');
        $this->em->persist(new TagLink($customer, 'gone_kind', self::NOTE_C, new \DateTimeImmutable(), null));
        $this->em->flush();
        $this->em->clear();

        $merged = $this->writes()->merge(new MergeTagsInput($client->id(), [$customer->id()]));

        self::assertSame(1, $merged->records);
        self::assertSame([['gone_kind' => 1]], array_map(static fn (TagSummary $tag): array => $tag->records, $this->reads()->list()));
        $added = $this->em->getRepository(AuditEntry::class)->findBy(['entityClass' => TagLink::class, 'action' => AuditAction::Created, 'rootClass' => TagLink::class]);
        self::assertCount(2, $added, 'A link no module roots is its own history.');
    }

    /**
     * @param callable(): mixed $write
     */
    private function assertRefused(callable $write, string $reason, RefusalKind $kind, ?string $field): TagsRefused
    {
        try {
            $write();
        } catch (TagsRefused $refusal) {
            self::assertSame($reason, $refusal->reason());
            self::assertSame($kind, $refusal->kind());
            self::assertSame($field, $refusal->field());
            self::assertNotSame('', $refusal->getMessage());

            return $refusal;
        }
        self::fail(\sprintf('The write was not refused as %s.', $reason));
    }

    /**
     * @param list<string> $names
     *
     * @return list<string>
     */
    private function sorted(array $names): array
    {
        sort($names);

        return $names;
    }
}
