<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Tags\Integration\Privacy;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Foresi\Privacy\Contract\PersonalValues;
use Foresi\Privacy\Contract\RecordValues;
use Foresi\Shared\Contract\Privacy\DataSubject;
use Foresi\Shared\Contract\Privacy\ErasureContext;
use Foresi\Shared\Contract\Privacy\FoundBy;
use Foresi\Shared\Contract\Privacy\FoundRecord;
use Foresi\Shared\Contract\Privacy\FoundRecords;
use Foresi\Shared\Domain\Id;
use Foresi\Tags\Domain\Tag;
use Foresi\Tags\Domain\TagColour;
use Foresi\Tags\Domain\TagLink;
use Foresi\Tags\Integration\Privacy\TagsPersonalData;
use Foresi\Tests\Support\Privacy\InMemoryPersonalDataExport;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\NativeClock;

final class TagsPersonalDataTest extends KernelTestCase
{
    private const string CONTACT = '01900000-0000-7000-8000-00000000c001';
    private const string OTHER_CONTACT = '01900000-0000-7000-8000-00000000c002';
    private const string USER = '01900000-0000-7000-8000-00000000a001';
    private const string OTHER_USER = '01900000-0000-7000-8000-00000000a002';

    private EntityManagerInterface $em;
    private MockClock $clock;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get('doctrine.orm.entity_manager');
        $tool = new SchemaTool($this->em);
        $metadata = $this->em->getMetadataFactory()->getAllMetadata();
        $tool->dropSchema($metadata);
        $tool->createSchema($metadata);
        $this->clock = new MockClock('2026-12-14 09:00:00', 'UTC');
        Clock::set($this->clock);
    }

    protected function tearDown(): void
    {
        Clock::set(new NativeClock());
        parent::tearDown();
    }

    public function testFindsTheTagsOfTheContact(): void
    {
        $vip = $this->tag('VIP', self::OTHER_USER);
        $onContact = $this->link($vip, 'contact', self::CONTACT, self::OTHER_USER);
        $this->link($vip, 'contact', self::OTHER_CONTACT, self::OTHER_USER);
        // A deal of the same id is not the contact.
        $this->link($vip, 'deal', self::CONTACT, self::OTHER_USER);
        $this->em->flush();

        self::assertSame(['tag_link '.$onContact->id().' contact'], $this->found(new DataSubject([self::CONTACT], [])));
    }

    public function testFindsTheTagsAndLinksTheUserCreatedOrTrashed(): void
    {
        $created = $this->tag('Created', self::USER);
        $trashed = $this->tag('Trashed', self::OTHER_USER);
        $trashed->trash(self::USER, $this->clock->now());
        $this->tag('Unrelated', self::OTHER_USER)->trash(self::OTHER_USER, $this->clock->now());
        $link = $this->link($created, 'deal', Id::generate(), self::USER);
        $this->link($created, 'deal', Id::generate(), self::OTHER_USER);
        $this->link($created, 'deal', Id::generate(), null);
        $this->em->flush();

        self::assertSame([
            'tag_link '.$link->id().' user',
            'tag '.$created->id().' user',
            'tag '.$trashed->id().' user',
        ], $this->found(new DataSubject([], [self::USER])));
    }

    public function testALinkOfTheContactTheUserCreatedIsFoundOnceByTheContact(): void
    {
        $link = $this->link($this->tag('VIP', self::OTHER_USER), 'contact', self::CONTACT, self::USER);
        $this->em->flush();

        self::assertSame(['tag_link '.$link->id().' contact'], $this->found(new DataSubject([self::CONTACT], [self::USER])));
    }

    public function testExportsTheLinksWithTheirTagsName(): void
    {
        $vip = $this->tag('VIP', self::USER);
        $link = $this->link($vip, 'contact', self::CONTACT, self::OTHER_USER);
        $this->tag('Unrelated', self::OTHER_USER);
        $this->em->flush();
        $this->em->clear();
        $subject = new DataSubject([self::CONTACT], [self::USER]);
        $export = new InMemoryPersonalDataExport();

        $this->source()->export($subject, $this->source()->find($subject), $export);

        self::assertSame([
            'tag' => [$vip->id()],
            'tag_link' => [$link->id()],
        ], array_map(array_keys(...), $export->records));
        self::assertSame('VIP', $export->valuesOf('tag', $vip->id())['name'] ?? null);
        self::assertSame(self::USER, $export->valuesOf('tag', $vip->id())['created_by'] ?? null);
        $values = $export->valuesOf('tag_link', $link->id());
        self::assertNotNull($values);
        self::assertSame('VIP', $values['tag_name']);
        self::assertSame($vip->id(), $values['tag_id']);
        self::assertSame('contact', $values['kind']);
        self::assertSame(self::CONTACT, $values['record_id']);
        self::assertSame('2026-12-14T09:00:00.000000+00:00', $values['created_at']);
        self::assertSame([], $export->files);
    }

    public function testExportsOnlyTheRecordsItIsGiven(): void
    {
        $link = $this->link($this->tag('VIP', self::USER), 'contact', self::CONTACT, null);
        $this->em->flush();
        $export = new InMemoryPersonalDataExport();

        $this->source()->export(new DataSubject([self::CONTACT], []), new FoundRecords(new FoundRecord('tag_link', $link->id(), FoundBy::Contact)), $export);

        self::assertSame(['tag_link' => [$link->id()]], array_map(array_keys(...), $export->records));
    }

    public function testExportsNothingForNothingFound(): void
    {
        $this->tag('VIP', self::USER);
        $this->em->flush();
        $export = new InMemoryPersonalDataExport();

        $this->source()->export(new DataSubject([], [self::USER]), new FoundRecords(), $export);

        self::assertSame([], $export->records);
    }

    public function testDeletesTheTagsOfTheContactAndKeepsTheUsersWork(): void
    {
        $vip = $this->tag('VIP', self::USER);
        $onContact = $this->link($vip, 'contact', self::CONTACT, self::USER);
        $onOther = $this->link($vip, 'contact', self::OTHER_CONTACT, self::OTHER_USER);
        $byUser = $this->link($vip, 'deal', Id::generate(), self::USER);
        $this->em->flush();
        $subject = new DataSubject([self::CONTACT], [self::USER], ['jana@example.com'], ['Jana Example']);
        $context = new ErasureContext(Id::generate(), $this->clock->now());

        $outcome = $this->source()->erase($subject, $this->source()->find($subject), $context);
        $this->em->flush();
        $this->em->clear();

        self::assertSame([
            'tag_link '.$onContact->id().' deleted',
            'tag_link '.$byUser->id().' erased',
            'tag '.$vip->id().' erased',
        ], array_map(static fn (\Foresi\Shared\Contract\Privacy\RecordErasure $one): string => $one->record.' '.$one->id.' '.$one->result->value, $outcome->records));
        self::assertNull($this->em->find(TagLink::class, $onContact->id()));
        self::assertSame(self::USER, $this->em->find(TagLink::class, $byUser->id())?->createdBy());
        self::assertNotNull($this->em->find(TagLink::class, $onOther->id()));
        $tag = $this->em->find(Tag::class, $vip->id());
        self::assertSame('VIP', $tag?->name());
        self::assertSame(self::USER, $tag->createdBy());
        self::assertSame([], $context->workAfterwards());
    }

    public function testARecordGoneSinceItWasFoundIsDeleted(): void
    {
        $gone = Id::generate();

        $outcome = $this->source()->erase(new DataSubject([self::CONTACT], []), new FoundRecords(new FoundRecord('tag_link', $gone, FoundBy::Contact)), new ErasureContext(Id::generate(), $this->clock->now()));

        self::assertSame(['tag_link '.$gone.' deleted'], array_map(static fn (\Foresi\Shared\Contract\Privacy\RecordErasure $one): string => $one->record.' '.$one->id.' '.$one->result->value, $outcome->records));
    }

    /**
     * @return list<string> each found record as "kind id reason"
     */
    private function found(DataSubject $subject): array
    {
        return array_map(static fn (FoundRecord $found): string => $found->record.' '.$found->id.' '.$found->by->value, $this->source()->find($subject)->all());
    }

    private function source(): TagsPersonalData
    {
        return new TagsPersonalData($this->em, self::getContainer()->get(RecordValues::class), self::getContainer()->get(PersonalValues::class));
    }

    private function tag(string $name, ?string $by): Tag
    {
        $tag = new Tag($name, TagColour::Blue, $this->clock->now(), $by);
        $this->em->persist($tag);

        return $tag;
    }

    private function link(Tag $tag, string $kind, string $recordId, ?string $by): TagLink
    {
        $link = new TagLink($tag, $kind, $recordId, $this->clock->now(), $by);
        $this->em->persist($link);

        return $link;
    }
}
