<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Contacts\Integration\Tags;

use Foresi\Audit\Application\AuditCorrelation;
use Foresi\Contacts\Integration\Import\PartyImportTarget;
use Foresi\Import\Application\Target\TargetRegistry;
use Foresi\Import\Contract\BlankCells;
use Foresi\Import\Contract\FieldDefinition;
use Foresi\Import\Contract\FieldType;
use Foresi\Import\Contract\ImportTarget;
use Foresi\Import\Contract\RowError;
use Foresi\Import\Contract\WriteResult;
use Foresi\Tags\Application\Api\TrashTagInput;
use Foresi\Tags\Application\TagWrites;
use Foresi\Tags\Domain\Tag;

/**
 * The tags of contacts in the import and the export (spec 36.18): one column of names
 * separated by commas, matched whatever their case, a new name made a tag even with
 * nobody signed in, as the import runs in the background; an undo gives back the tags
 * the contact had, and an export imports again without a change.
 */
final class ContactTagsImportTest extends ContactTagsTestCase
{
    private const string CORRELATION = 'import:1';

    private ImportTarget $target;

    protected function setUp(): void
    {
        parent::setUp();
        $this->target = self::getContainer()->get(TargetRegistry::class)->get(PartyImportTarget::KEY);
    }

    public function testTheTagsAreOneColumnOfText(): void
    {
        $fields = array_values(array_filter($this->target->fields(), static fn (FieldDefinition $field): bool => 'tags' === $field->key));

        self::assertCount(1, $fields);
        self::assertSame(FieldType::Text, $fields[0]->type);
        self::assertSame('import.field.party.tags', $fields[0]->labelKey);
        self::assertSame(['stitky', 'stitek', 'tags', 'tag'], $fields[0]->aliases);
    }

    public function testANewContactGetsTheTagsItNamesAndANewNameBecomesATag(): void
    {
        $vip = $this->tag('VIP');

        $id = $this->create(['tags' => 'vip, Key account, , VIP'])->id;

        self::assertSame(['Key account', 'VIP'], $this->names($id));
        self::assertSame($vip, $this->tags()->on($id)[1]['id']);
        $made = $this->em->getRepository(Tag::class)->findOneBy(['name' => 'Key account']);
        self::assertInstanceOf(Tag::class, $made);
        self::assertNull($made->createdBy(), 'made by the import, with nobody signed in');
    }

    public function testAnUpdateReplacesTheTagsAndItsUndoGivesThemBack(): void
    {
        $vip = $this->tag('VIP');
        $old = $this->tag('Old');
        $gone = $this->tag('Gone');
        $id = $this->contact('Example Client');
        $this->tagContact($id, [$vip, $old, $gone]);

        $result = $this->update($id, ['tags' => 'VIP, Partner']);
        self::assertSame(['Partner', 'VIP'], $this->names($id));

        $this->as(fn (): Tag => self::getContainer()->get(TagWrites::class)->trash(new TrashTagInput($gone)));
        $this->target->revert($id, $result->before);
        $this->em->flush();

        self::assertSame(['Old', 'VIP'], $this->names($id), 'a tag in the trash since stays off');
        self::assertNotNull($this->em->getRepository(Tag::class)->findOneBy(['name' => 'Partner']), 'the tag the import made stays');
    }

    public function testAnEmptyCellKeepsTheTagsUnlessTheImportClearsBlankCells(): void
    {
        $vip = $this->tag('VIP');
        $id = $this->contact('Example Client');
        $this->tagContact($id, [$vip]);

        $this->update($id, ['tags' => null]);
        $this->update($id, ['display_name' => 'Example Client']);
        self::assertSame(['VIP'], $this->names($id));

        $this->update($id, ['tags' => null], BlankCells::Clear);
        self::assertSame([], $this->names($id));
    }

    public function testTheSameTagsChangeNothing(): void
    {
        $vip = $this->tag('VIP');
        $id = $this->contact('Example Client');
        $this->tagContact($id, [$vip]);

        $this->update($id, ['tags' => 'vip']);

        self::assertSame(0, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM audit_entry WHERE correlation_id = ?', [self::CORRELATION]));
    }

    public function testANameLongerThanATagTakesIsAnError(): void
    {
        $long = str_repeat('a', 61);

        self::assertEquals(
            [new RowError('tags', 'import.error.too_long', ['value' => $long, 'max' => 60])],
            array_values(array_filter($this->target->validate(['display_name' => 'Example Client', 'tags' => 'VIP, '.$long]), static fn (RowError $error): bool => 'tags' === $error->field)),
        );
        self::assertSame([], array_values(array_filter($this->target->validate(['display_name' => 'Example Client', 'tags' => str_repeat('a', 60)]), static fn (RowError $error): bool => 'tags' === $error->field)));
    }

    public function testTheExportWritesTheNamesTheImportReadsBack(): void
    {
        $id = $this->contact('Example Client');
        $this->tagContact($id, [$this->tag('VIP'), $this->tag('Key account')]);
        $this->em->clear();

        $row = [...$this->target->export([$id])][0];
        self::assertSame('Key account, VIP', $row['tags']);

        $this->update($id, ['tags' => $row['tags']], BlankCells::Clear);
        self::assertSame(0, (int) $this->em->getConnection()->fetchOne("SELECT COUNT(*) FROM audit_entry WHERE correlation_id = ? AND entity_class LIKE '%TagLink'", [self::CORRELATION]));
    }

    /**
     * @param array<string, mixed> $values
     */
    private function create(array $values): WriteResult
    {
        return $this->write(fn (): WriteResult => $this->target->create($values + ['display_name' => 'Example Client']));
    }

    /**
     * @param array<string, mixed> $values
     */
    private function update(string $id, array $values, BlankCells $blankCells = BlankCells::Keep): WriteResult
    {
        return $this->write(fn (): WriteResult => $this->target->update($id, $values, $blankCells));
    }

    /**
     * As an import writes, in the background with nobody signed in.
     *
     * @param \Closure(): WriteResult $write
     */
    private function write(\Closure $write): WriteResult
    {
        $result = self::getContainer()->get(AuditCorrelation::class)->within(self::CORRELATION, $write);
        $this->em->flush();
        $this->em->clear();

        return $result;
    }

    /**
     * @return list<string>
     */
    private function names(string $contactId): array
    {
        return array_column($this->tags()->of([$contactId])[$contactId] ?? [], 'name');
    }
}
