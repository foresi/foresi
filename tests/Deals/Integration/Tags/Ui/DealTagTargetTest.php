<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Deals\Integration\Tags\Ui;

use Foresi\Deals\Application\Api\CreateDealInput;
use Foresi\Deals\Application\Api\TrashDealInput;
use Foresi\Deals\Application\Api\UpdateDealInput;
use Foresi\Deals\Application\DealReads;
use Foresi\Deals\Application\DealTags;
use Foresi\Deals\Application\View\DealLists;
use Foresi\Deals\Application\View\DealQueries;
use Foresi\Deals\Domain\Deal;
use Foresi\Deals\Integration\Tags\DealTagTarget;
use Foresi\Deals\Integration\Ui\Column\DealColumns;
use Foresi\Shared\Application\View\Condition;
use Foresi\Shared\Application\View\ViewFilter;
use Foresi\Shared\Contract\Refused;
use Foresi\Tags\Application\Api\CreateTagInput;
use Foresi\Tags\Application\Api\MergeTagsInput;
use Foresi\Tags\Application\TagWrites;
use Foresi\Tags\Contract\TagAuditRoot;
use Foresi\Tests\Deals\Support\SalesTestCase;
use Foresi\Tests\Support\Rebuilt;
use Foresi\Ui\Contract\Attribute;

/**
 * Deals as records the Tags module tags (spec 36.18): who sees and tags a deal, a
 * kind other than a deal, the writes of the API by ids, names, added and removed
 * ones with their deals.deal.updated naming "tags", and the filter by tags of the
 * search and of the list, whose column shows them.
 */
final class DealTagTargetTest extends SalesTestCase
{
    public function testTheStaffSeeAndTagADealOutOfTheTrash(): void
    {
        $deal = $this->deal()->id();

        self::assertTrue($this->target()->canSee(DealTagTarget::KIND, $deal));
        self::assertTrue($this->target()->canTag(DealTagTarget::KIND, $deal));
        $this->signIn($this->member);
        self::assertTrue($this->target()->canTag(DealTagTarget::KIND, $deal));

        $this->signIn($this->owner);
        $this->deals()->trash(new TrashDealInput($deal));
        self::assertTrue($this->target()->canSee(DealTagTarget::KIND, $deal), 'its page shows a deal in the trash');
        self::assertFalse($this->target()->canTag(DealTagTarget::KIND, $deal), 'but no one changes it there');

        $this->signIn($this->guest);
        self::assertFalse($this->target()->canSee(DealTagTarget::KIND, $deal));
        self::assertFalse($this->target()->canTag(DealTagTarget::KIND, $deal));
    }

    public function testAnotherKindOrIdIsNoDeal(): void
    {
        $deal = $this->deal()->id();

        self::assertSame(['deal'], $this->target()->kinds());
        self::assertSame('deals.deals.title', $this->target()->kindLabel(DealTagTarget::KIND));
        self::assertSame('Roof audit', $this->target()->label(DealTagTarget::KIND, $deal));
        self::assertSame('/deals/'.$deal, $this->target()->url(DealTagTarget::KIND, $deal));
        self::assertEquals(new TagAuditRoot(Deal::class, $deal), $this->target()->auditRoot(DealTagTarget::KIND, $deal));
        self::assertNull($this->target()->label('task', $deal));
        self::assertNull($this->target()->url('task', $deal));
        self::assertNull($this->target()->auditRoot('task', $deal));
        self::assertFalse($this->target()->canSee(DealTagTarget::KIND, 'not-an-id'));

        $this->target()->tagsChanged('task', $deal);
        self::assertSame([], $this->events('deals.deal.updated'));
    }

    public function testAChangeOfItsTagsTouchesTheDealAndNamesTheTags(): void
    {
        $deal = $this->deal();
        $this->clock->modify('+1 hour');

        $this->deals()->update(new UpdateDealInput($deal->id(), addTags: ['Urgent']));

        self::assertEquals(new \DateTimeImmutable('2026-11-23 11:00:00'), $this->reload(Deal::class, $deal->id())->updatedAt());
        self::assertSame([
            ['deal_id' => $deal->id(), 'status' => 'open', 'stage_id' => $this->stages['inquiry']->id(), 'custom_fields' => [], 'changed' => []],
            ['deal_id' => $deal->id(), 'status' => 'open', 'stage_id' => $this->stages['inquiry']->id(), 'custom_fields' => [], 'changed' => ['tags']],
        ], $this->events('deals.deal.updated'));
    }

    public function testTheWritesGiveTheTagsByIdsNamesAndChanges(): void
    {
        $vip = $this->tag('VIP');
        $deal = $this->deals()->create(new CreateDealInput('Roof audit', $this->client->id(), tagIds: [$vip]))->id();
        self::assertSame(['VIP'], $this->names($deal));
        $other = $this->deals()->create(new CreateDealInput('Facade', $this->client->id(), tags: ['vip', 'Retainer']))->id();
        self::assertSame(['Retainer', 'VIP'], $this->names($other), 'a name whatever its case; one of no tag creates it');

        $this->deals()->update(new UpdateDealInput($other, addTags: ['Soon'], removeTags: [$vip, 'Nothing']));
        self::assertSame(['Retainer', 'Soon'], $this->names($other));
        $this->deals()->update(new UpdateDealInput($other, title: 'Facade 2026'));
        self::assertSame(['Retainer', 'Soon'], $this->names($other), 'a write that names no tags keeps them');

        try {
            $this->deals()->update(new UpdateDealInput($other, tagIds: [$vip], addTags: ['Soon']));
            self::fail('Replacing and changing the tags at once was taken.');
        } catch (Refused $refused) {
            self::assertSame(['tags_conflict', 'tags'], [$refused->reason(), $refused->field()]);
        }

        $this->deals()->update(new UpdateDealInput($other, tagIds: []));
        self::assertSame([], $this->names($other));
    }

    public function testTheSearchFindsTheDealsWithAnyOfTheTags(): void
    {
        $vip = $this->tag('VIP');
        $roof = $this->deals()->create(new CreateDealInput('Roof audit', $this->client->id(), tagIds: [$vip]))->id();
        $facade = $this->deals()->create(new CreateDealInput('Facade', $this->client->id(), tags: ['Retainer']))->id();
        $this->deal('Chimney');

        self::assertSame([$roof], $this->found([$vip]));
        self::assertSame([$facade, $roof], $this->found(['retainer', 'vip']), 'names whatever their case, any of them');
        self::assertSame([], $this->found(['Nothing']), 'a filter naming no tag there is finds nothing');
        self::assertCount(3, $this->found(null));
    }

    public function testAMergeOfTagsTouchesTheDealAsAChangeOfItsOwnDoes(): void
    {
        $client = $this->tag('Client');
        $deal = $this->deals()->create(new CreateDealInput('Roof audit', $this->client->id(), tags: ['Customer']));
        $this->clock->modify('+1 hour');

        self::getContainer()->get(TagWrites::class)->merge(new MergeTagsInput($client, [$this->idOf('Customer')]));

        self::assertSame(['Client'], $this->names($deal->id()));

        self::assertEquals(new \DateTimeImmutable('2026-11-23 11:00:00'), $this->reload(Deal::class, $deal->id())->updatedAt());
        self::assertFalse($this->target()->canTag(DealTagTarget::KIND, '0192f6b4-0000-7000-8000-000000000000'), 'a deal that does not exist');
    }

    public function testThePortGivesTheTagsOfManyDealsAndWhatTheirPageOffers(): void
    {
        $vip = $this->tag('VIP', 'amber');
        $roof = $this->deals()->create(new CreateDealInput('Roof audit', $this->client->id(), tagIds: [$vip]))->id();
        $facade = $this->deals()->create(new CreateDealInput('Facade', $this->client->id(), tags: ['VIP', 'Retainer']))->id();

        $of = $this->dealTags()->of([$roof, $facade]);
        self::assertSame(['VIP'], array_column($of[$roof] ?? [], 'name'));
        self::assertSame(['Retainer', 'VIP'], array_column($of[$facade] ?? [], 'name'));
        self::assertSame(['id' => $vip, 'name' => 'VIP', 'colour' => 'amber'], $this->dealTags()->all()[1]);

        $panel = $this->dealTags()->panel($roof, '/deals');
        self::assertIsArray($panel['options']);
        self::assertSame(['value' => $vip, 'label' => 'VIP', 'tone' => 'amber'], $panel['options'][1]);
        self::assertSame([true, true, '/deals'], [$panel['canTag'], $panel['canCreate'], $panel['return']]);

        $this->deals()->trash(new TrashDealInput($roof));
        $panel = $this->dealTags()->panel($roof, '/deals');
        self::assertSame([[], false, false], [$panel['options'], $panel['canTag'], $panel['canCreate']], 'a deal in the trash shows its tags, no picker');
        self::assertIsArray($panel['tags']);
        self::assertSame(['VIP'], array_column($panel['tags'], 'name'));
    }

    public function testWithoutTheTagsModuleAWriteThatNamesTagsIsRefusedAndAFilterFindsNothing(): void
    {
        $writes = Rebuilt::with($this->deals(), 'tags', null);
        $deal = $writes->create(new CreateDealInput('Roof audit', $this->client->id()))->id();
        $writes->update(new UpdateDealInput($deal, title: 'Roof inspection'));
        self::assertSame('Roof inspection', $this->reload(Deal::class, $deal)->title());

        foreach ([
            fn () => $writes->create(new CreateDealInput('Facade', $this->client->id(), tags: ['VIP'])),
            fn () => $writes->create(new CreateDealInput('Facade', $this->client->id(), tagIds: [])),
            static fn () => $writes->update(new UpdateDealInput($deal, addTags: ['VIP'])),
            static fn () => $writes->update(new UpdateDealInput($deal, removeTags: ['VIP'])),
        ] as $write) {
            try {
                $write();
                self::fail('A write naming tags was taken without the Tags module.');
            } catch (Refused $refused) {
                self::assertSame('tags_unavailable', $refused->reason());
            }
        }

        $reads = Rebuilt::with($this->reads(), 'tags', null);
        self::assertSame([], $reads->deals(tags: ['VIP']));
        self::assertCount(1, $reads->deals());
    }

    public function testTheValuesOfAFilterAreSeparatedByCommas(): void
    {
        self::assertSame(['VIP', 'retainer'], DealReads::tagValues(' VIP, ,retainer '));
        self::assertSame(['VIP'], DealReads::tagValues('VIP'));
        self::assertNull(DealReads::tagValues('  '));
        self::assertNull(DealReads::tagValues(null));
    }

    public function testTheListFiltersByTagsAndShowsThem(): void
    {
        $vip = $this->tag('VIP', 'amber');
        $roof = $this->deals()->create(new CreateDealInput('Roof audit', $this->client->id(), tagIds: [$vip]))->id();
        $this->deal('Chimney');
        $this->em->clear();

        $field = $this->lists()->list()->field(DealLists::TAGS);
        self::assertNotNull($field);
        self::assertSame(DealLists::SOURCE_TAG, $field->source);
        self::assertTrue($this->lists()->hasTags());

        $titles = fn (Condition $condition): array => array_map(static fn (Deal $deal): string => $deal->title(), $this->queries()->index(ViewFilter::all($condition)));
        self::assertSame(['Roof audit'], $titles(new Condition(DealLists::TAGS, 'is_any_of', [$vip])));
        self::assertSame(['Chimney'], $titles(new Condition(DealLists::TAGS, 'is_empty')));
        self::assertSame(['Chimney'], $titles(new Condition(DealLists::TAGS, 'is_not', $vip)));

        // The list's page read the tags of its rows, which the column shows as badges; an instance without Ui has no page.
        if (class_exists(DealColumns::class)) {
            $columns = iterator_to_array(self::getContainer()->get(DealColumns::class)->attributes(DealColumns::LIST));
            $tags = array_values(array_filter($columns, static fn (Attribute $attribute): bool => 'tags' === $attribute->key))[0] ?? null;
            self::assertInstanceOf(Attribute::class, $tags);
        }
        self::assertSame([['id' => $vip, 'name' => 'VIP', 'colour' => 'amber']], $this->dealTags()->on($roof));
    }

    /**
     * @param list<string>|null $tags
     *
     * @return list<string> the ids of the deals the search finds
     */
    private function found(?array $tags): array
    {
        return array_map(static fn (Deal $deal): string => $deal->id(), $this->reads()->deals(tags: $tags));
    }

    private function idOf(string $name): string
    {
        $tags = array_column($this->dealTags()->all(), 'id', 'name');

        return $tags[$name] ?? throw new \LogicException('No tag '.$name.'.');
    }

    private function tag(string $name, ?string $colour = null): string
    {
        return self::getContainer()->get(TagWrites::class)->create(new CreateTagInput($name, $colour))->id();
    }

    /**
     * @return list<string>
     */
    private function names(string $deal): array
    {
        return array_column($this->dealTags()->of([$deal])[$deal] ?? [], 'name');
    }

    private function target(): DealTagTarget
    {
        return self::getContainer()->get(DealTagTarget::class);
    }

    private function dealTags(): DealTags
    {
        return self::getContainer()->get(DealTags::class);
    }

    private function lists(): DealLists
    {
        return self::getContainer()->get(DealLists::class);
    }

    private function queries(): DealQueries
    {
        return self::getContainer()->get(DealQueries::class);
    }
}
