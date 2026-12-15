<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Tags\Application;

use Foresi\Audit\Domain\AuditAction;
use Foresi\Audit\Domain\AuditEntry;
use Foresi\Shared\Contract\RefusalKind;
use Foresi\Tags\Application\Api\TrashTagInput;
use Foresi\Tags\Application\Api\UpdateTagInput;
use Foresi\Tags\Application\TagsRefused;
use Foresi\Tags\Contract\TagChange;
use Foresi\Tags\Contract\TagView;
use Foresi\Tags\Domain\Tag;
use Foresi\Tags\Domain\TagLink;
use Foresi\Tests\Tags\Fixtures\FixtureNote;
use Foresi\Tests\Tags\Fixtures\FixtureTagTarget;
use Foresi\Tests\Tags\Support\TagsTestCase;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * Contract\Tags as another module uses it: the tags of its records, setting
 * them, and the relation its lists filter by.
 */
final class RecordTagsTest extends TagsTestCase
{
    private const string NOTE_A = '0193a000-0000-7000-8000-00000000000a';
    private const string NOTE_B = '0193a000-0000-7000-8000-00000000000b';

    public function testTheTagsOfRecordsAreReadAtOnce(): void
    {
        $urgent = $this->tag('Urgent');
        $vip = $this->tag('VIP', 'pink');
        $this->tagNote(self::NOTE_A, [$urgent, $vip]);
        $this->tagNote(self::NOTE_B, [$vip]);

        $tags = $this->tags()->of(FixtureTagTarget::KIND, [self::NOTE_A, self::NOTE_B, 'not-an-id']);

        self::assertSame([self::NOTE_A, self::NOTE_B], $this->sortedKeys($tags));
        self::assertEquals([new TagView($vip->id(), 'VIP', 'pink')], $tags[self::NOTE_B]);
        self::assertSame(['id' => $vip->id(), 'name' => 'VIP', 'colour' => 'pink'], $tags[self::NOTE_B][0]->toArray());
        self::assertSame([], $this->tags()->of(FixtureTagTarget::KIND, ['not-an-id']));
        self::assertSame([], $this->tags()->of('another_kind', [self::NOTE_A]));
    }

    public function testSettingTagsAddsAndRemovesOnlyWhatChangedAndTellsTheModule(): void
    {
        $urgent = $this->tag('Urgent');
        $vip = $this->tag('VIP');
        $late = $this->tag('Late');
        $this->tagNote(self::NOTE_A, [$urgent, $vip]);
        $first = $this->links();

        $this->tagNote(self::NOTE_A, [$vip, $late]);

        self::assertSame(['Late', 'VIP'], $this->sortedNames(self::NOTE_A));
        self::assertContains($first[$vip->id()], $this->links(), 'A tag the record keeps keeps its link.');
        self::assertSame([self::NOTE_A, self::NOTE_A], $this->notes()->changed);

        $this->tagNote(self::NOTE_A, [$late, $vip]);
        self::assertSame([self::NOTE_A, self::NOTE_A], $this->notes()->changed, 'Nothing changed, so the module is not told.');

        $this->em->clear();
        $this->tagNote(self::NOTE_A, []);
        self::assertSame([], $this->namesOn(self::NOTE_A));
        self::assertSame([self::NOTE_A, self::NOTE_A, self::NOTE_A], $this->notes()->changed, 'Taking tags off is a change too.');
        $removed = $this->em->getRepository(AuditEntry::class)->findBy(['entityClass' => TagLink::class, 'action' => AuditAction::Deleted]);
        self::assertCount(3, $removed);
        foreach ($removed as $entry) {
            self::assertSame([FixtureNote::class, self::NOTE_A], [$entry->rootClass(), $entry->rootId()]);
        }
    }

    public function testAModuleWithoutASignedInPersonSetsTags(): void
    {
        $urgent = $this->tag('Urgent');
        self::getContainer()->get(TokenStorageInterface::class)->setToken(null);

        $this->tagNote(self::NOTE_A, [$urgent]);
        $this->em->clear();

        $links = $this->em->getRepository(TagLink::class)->findAll();
        self::assertCount(1, $links);
        self::assertNull($links[0]->createdBy());
    }

    public function testATrashedTagStaysOnItsRecordsWhateverTheyAreSetTo(): void
    {
        $urgent = $this->tag('Urgent');
        $vip = $this->tag('VIP');
        $this->tagNote(self::NOTE_A, [$urgent, $vip]);
        $this->writes()->trash(new TrashTagInput($urgent->id()));

        $this->tagNote(self::NOTE_A, []);

        self::assertCount(1, $this->links(), 'The link of the trashed tag waits for its restore.');
        $this->refused(fn () => $this->tagNote(self::NOTE_A, [$urgent]), 'tag_not_found', RefusalKind::Invalid, 'tagIds');
    }

    public function testOnlyARecordTheModuleLetsBeTaggedIsTagged(): void
    {
        $urgent = $this->tag('Urgent');
        $this->notes()->locked = [self::NOTE_B];

        $this->refused(fn () => $this->tagNote(self::NOTE_B, [$urgent]), 'not_found', RefusalKind::NotFound, null);
        $this->refused(fn () => $this->tagNote('not-an-id', [$urgent]), 'not_found', RefusalKind::NotFound, null);
        $this->refused(fn () => $this->tags()->set('another_kind', self::NOTE_A, [$urgent->id()]), 'not_found', RefusalKind::NotFound, null);
        $this->refused(fn () => $this->tags()->set(FixtureTagTarget::KIND, self::NOTE_A, ['nope']), 'tag_not_found', RefusalKind::Invalid, 'tagIds');
        self::assertSame([], $this->links());
    }

    public function testAllIsTheLiveTagsByName(): void
    {
        $vip = $this->tag('VIP', 'pink');
        $urgent = $this->tag('urgent', 'red');
        $this->writes()->trash(new TrashTagInput($this->tag('Old')->id()));

        self::assertEquals([new TagView($urgent->id(), 'urgent', 'red'), new TagView($vip->id(), 'VIP', 'pink')], $this->tags()->all());
    }

    public function testAChangeReplacesByIdOrByNameAndANewNameIsCreated(): void
    {
        $urgent = $this->tag('Urgent');
        $vip = $this->tag('VIP');

        self::assertSame([$vip->id()], $this->tags()->changed([$urgent->id()], new TagChange(ids: [$vip->id(), $vip->id()])));
        $named = $this->tags()->changed([], new TagChange(names: ['  urgent ', 'Launch  week', 'launch week', $vip->id()]));
        self::assertCount(3, $named, 'a name whatever its case and spaces, a new one once, an id as itself');
        self::assertSame([$urgent->id(), $vip->id()], [$named[0], $named[2]]);
        $launch = $this->em->find(Tag::class, $named[1]);
        self::assertInstanceOf(Tag::class, $launch);
        self::assertSame('Launch week', $launch->name());
        self::assertSame([], $this->tags()->changed([$urgent->id()], new TagChange(ids: [])));
    }

    public function testAChangeAddsAndRemovesKeepingTheOthers(): void
    {
        $urgent = $this->tag('Urgent');
        $vip = $this->tag('VIP');
        $late = $this->tag('Late');

        $changed = $this->tags()->changed([$urgent->id(), $vip->id()], new TagChange(add: ['late', $urgent->id(), 'Fresh'], remove: ['vip', 'nothing', '0193a000-0000-7000-8000-0000000000ff']));

        self::assertCount(3, $changed);
        self::assertSame([$urgent->id(), $late->id()], \array_slice($changed, 0, 2), 'what it had first, then what was added, each once');
        self::assertNotContains($vip->id(), $changed, 'a name or id it does not have changes nothing');
        self::assertSame([$urgent->id()], $this->tags()->changed([$urgent->id()], new TagChange()));
    }

    public function testAChangeAnswersEachTagOnceInTheOrderItCameAsAList(): void
    {
        $urgent = $this->tag('Urgent')->id();
        $vip = $this->tag('VIP')->id();
        $late = $this->tag('Late')->id();

        self::assertSame([$urgent, $vip], $this->tags()->changed([], new TagChange(ids: [$urgent, $urgent, $vip])));
        self::assertSame([$urgent, $vip, $late], $this->tags()->changed([$urgent, $urgent, $vip], new TagChange(add: [$late])));
        self::assertSame([$vip, $late], $this->tags()->changed([$urgent, $vip, $late], new TagChange(remove: ['urgent'])));
        $this->refused(fn (): array => $this->tags()->changed([$urgent], new TagChange(add: ['0193a000-0000-7000-8000-0000000000ff'])), 'tag_not_found', RefusalKind::Invalid, 'addTags');
    }

    public function testAChangeIsRefusedWhenItCannotHold(): void
    {
        $urgent = $this->tag('Urgent');

        $this->refused(fn (): array => $this->tags()->changed([], new TagChange(ids: [$urgent->id()], names: ['VIP'])), 'tags_conflict', RefusalKind::Invalid, 'tags');
        $this->refused(fn (): array => $this->tags()->changed([], new TagChange(ids: [$urgent->id()], add: ['VIP'])), 'tags_conflict', RefusalKind::Invalid, 'tags');
        $this->refused(fn (): array => $this->tags()->changed([], new TagChange(names: ['VIP'], remove: ['Urgent'])), 'tags_conflict', RefusalKind::Invalid, 'tags');
        $this->refused(fn (): array => $this->tags()->changed([], new TagChange(ids: ['0193a000-0000-7000-8000-0000000000ff'])), 'tag_not_found', RefusalKind::Invalid, 'tagIds');
        $this->refused(fn (): array => $this->tags()->changed([], new TagChange(names: [' '])), 'name_required', RefusalKind::Invalid, 'tags');
        $this->refused(fn (): array => $this->tags()->changed([], new TagChange(add: [str_repeat('a', Tag::MAX_NAME + 1)])), 'name_too_long', RefusalKind::Invalid, 'addTags');
        $this->writes()->trash(new TrashTagInput($urgent->id()));
        $this->refused(fn (): array => $this->tags()->changed([], new TagChange(ids: [$urgent->id()])), 'tag_not_found', RefusalKind::Invalid, 'tagIds');

        // A guest names only tags that exist.
        $vip = $this->tag('VIP');
        $this->signIn($this->guest);
        self::assertSame([$vip->id()], $this->tags()->changed([], new TagChange(names: ['vip'])));
        $this->refused(fn (): array => $this->tags()->changed([], new TagChange(names: ['New one'])), 'tag_not_found', RefusalKind::Invalid, 'tags');
        $this->refused(fn (): array => $this->tags()->changed([], new TagChange(add: ['New one'])), 'tag_not_found', RefusalKind::Invalid, 'addTags');
        self::assertCount(2, $this->em->getRepository(Tag::class)->findAll());
    }

    public function testForgettingARecordTakesItsTagsOffQuietly(): void
    {
        $urgent = $this->tag('Urgent');
        $vip = $this->tag('VIP');
        $this->tagNote(self::NOTE_A, [$urgent, $vip]);
        $this->tagNote(self::NOTE_B, [$vip]);
        $told = $this->notes()->changed;

        $this->tags()->forget(FixtureTagTarget::KIND, self::NOTE_A);
        $this->tags()->forget(FixtureTagTarget::KIND, 'not-an-id');

        self::assertSame([], $this->namesOn(self::NOTE_A));
        self::assertSame(['VIP'], $this->namesOn(self::NOTE_B));
        self::assertSame($told, $this->notes()->changed, 'the module forgets its own record, so it is not told');
        self::assertCount(2, $this->em->getRepository(AuditEntry::class)->findBy(['entityClass' => TagLink::class, 'action' => AuditAction::Deleted]));
    }

    public function testMatchingFindsTheTagsAValueNamesAndCreatesNone(): void
    {
        $urgent = $this->tag('Urgent');
        $vip = $this->tag('VIP');
        $old = $this->tag('Old');
        $this->writes()->trash(new TrashTagInput($old->id()));

        self::assertSame([$vip->id(), $urgent->id()], $this->tags()->matching(['vip', ' URGENT ', $urgent->id(), 'Nobody', 'Old', $old->id(), '', str_repeat('x', 61)]));
        self::assertSame([$vip->id(), $urgent->id()], $this->tags()->matching(['VIP', 'vip', 'Urgent']), 'each tag once, in a list');
        self::assertSame([], $this->tags()->matching([]));
        self::assertCount(3, $this->em->getRepository(Tag::class)->findAll());
    }

    public function testAHistoryEntryOfALinkNamesItsTagThoseDeletedSinceToo(): void
    {
        $urgent = $this->tag('Urgent');
        $gone = $this->tag('Gone');
        $this->writes()->update(new UpdateTagInput($gone->id(), 'Gone for good'));
        $goneId = $gone->id();
        $this->em->remove($gone);
        $this->em->flush();

        self::assertSame(['name' => 'Urgent', 'removed' => false], $this->tags()->historyChange(TagLink::class, ['tag' => [null, $urgent->id()], 'kind' => [null, 'fixture_note']]));
        self::assertSame(['name' => 'Urgent', 'removed' => true], $this->tags()->historyChange(TagLink::class, ['tag' => [$urgent->id(), null]]));
        self::assertSame(['name' => 'Gone for good', 'removed' => true], $this->tags()->historyChange(TagLink::class, ['tag' => [$goneId, null]]));
        self::assertSame(['name' => '', 'removed' => false], $this->tags()->historyChange(TagLink::class, ['tag' => [null, '0193a000-0000-7000-8000-0000000000ff']]));
        self::assertNull($this->tags()->historyChange(FixtureNote::class, ['tag' => [null, $urgent->id()]]));
        self::assertNull($this->tags()->historyChange(TagLink::class, ['recordId' => [null, self::NOTE_A]]));
        self::assertNull($this->tags()->historyChange(TagLink::class, ['tag' => [null, 'not-an-id']]));
    }

    public function testTheRelationFiltersARecordByTheNamesOfItsLiveTags(): void
    {
        $relation = $this->tags()->relation('fixture_note', 'note');

        self::assertSame('tags', $relation->key);
        self::assertSame('tags.relation.tags', $relation->label);
        self::assertSame('tags_tag.name', $relation->name);
        self::assertSame('tags.relation.name', $relation->nameLabel);
        self::assertSame(\sprintf("%s tags_link, %s tags_tag WHERE tags_link.tag = tags_tag AND tags_tag.deletedAt IS NULL AND tags_link.kind = 'fixture_note' AND tags_link.recordId = note.id", TagLink::class, Tag::class), $relation->within);
        self::assertTrue($relation->many());

        foreach ([['Fixture', 'note'], ['fixture_note', 'n.id'], ["x' OR 1=1", 'note']] as [$kind, $alias]) {
            try {
                $this->tags()->relation($kind, $alias);
                self::fail($kind.' '.$alias);
            } catch (\InvalidArgumentException $error) {
                self::assertStringContainsString('snake case', $error->getMessage());
            }
        }
    }

    /**
     * @return array<string, string> link id by tag id
     */
    private function links(): array
    {
        $links = [];
        foreach ($this->em->getRepository(TagLink::class)->findAll() as $link) {
            $links[$link->tag()->id()] = $link->id();
        }

        return $links;
    }

    /**
     * @param callable(): mixed $write
     */
    private function refused(callable $write, string $reason, RefusalKind $kind, ?string $field): void
    {
        try {
            $write();
        } catch (TagsRefused $refusal) {
            self::assertSame([$reason, $kind, $field], [$refusal->reason(), $refusal->kind(), $refusal->field()]);

            return;
        }
        self::fail(\sprintf('Not refused as %s.', $reason));
    }

    /**
     * @param array<string, mixed> $tags
     *
     * @return list<string>
     */
    private function sortedKeys(array $tags): array
    {
        $keys = array_map(strval(...), array_keys($tags));
        sort($keys);

        return $keys;
    }

    /**
     * @return list<string>
     */
    private function sortedNames(string $noteId): array
    {
        $names = $this->namesOn($noteId);
        sort($names);

        return $names;
    }
}
