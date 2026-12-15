<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Shared\Infrastructure\Privacy;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Foresi\Shared\Contract\Privacy\NotPersonalData;
use Foresi\Shared\Contract\Privacy\PersonalData;
use Foresi\Shared\Contract\Privacy\PersonalDataKind;
use Foresi\Shared\Infrastructure\Privacy\PersonalDataDeclarations;
use Foresi\Tests\Shared\Fixtures\Field\FixtureNoteFields;
use Foresi\Tests\Shared\Fixtures\Privacy\FixturePerson;
use Foresi\Tests\Shared\Fixtures\TestPrice;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * Every column of text of an entity says whether it is personal data (ADR
 * 0058), so the export and the erasure of a person reach it: a new one declares
 * itself with PersonalData or NotPersonalData. The columns that were there when
 * the declarations came, reviewed as holding no personal data, are listed in
 * not-personal-data.yaml instead; an entry that is declared or gone fails.
 * The baseline lists the entities of every module of Foresi; those of a
 * module that is not installed are left out, so the test runs in any subset.
 */
final class PersonalDataDeclarationsTest extends KernelTestCase
{
    private const string BASELINE = __DIR__.'/not-personal-data.yaml';

    /** The column types that hold text a person may have written or be named in. */
    private const array TEXT_TYPES = ['string', 'ascii_string', 'text', 'json', 'simple_array', 'vat_id'];

    public function testEveryColumnOfTextSaysWhetherItIsPersonalData(): void
    {
        $baseline = $this->baseline();
        $undeclared = [];
        foreach ($this->textColumns() as [$metadata, $field]) {
            if (null === new PersonalDataDeclarations()->of($metadata, $field) && !\in_array($field, $baseline[$metadata->getName()] ?? [], true)) {
                $undeclared[] = $metadata->getName().'::'.$field;
            }
        }

        self::assertSame([], $undeclared, 'Declare the property with #[PersonalData] or #[NotPersonalData] (Foresi\Shared\Contract\Privacy).');
    }

    public function testEveryColumnOfTheBaselineIsStillThereAndUndeclared(): void
    {
        $columns = [];
        foreach ($this->textColumns() as [$metadata, $field]) {
            if (null === new PersonalDataDeclarations()->of($metadata, $field)) {
                $columns[$metadata->getName()][] = $field;
            }
        }
        $stale = [];
        foreach ($this->baseline() as $class => $fields) {
            if (!class_exists($class)) {
                // The entity of a module this installation does not have.
                continue;
            }
            foreach (array_diff($fields, $columns[$class] ?? []) as $field) {
                $stale[] = $class.'::'.$field;
            }
        }

        self::assertSame([], $stale, 'It is declared or gone, so take it out of '.self::BASELINE);
    }

    public function testAColumnTakesTheDeclarationOfItsProperty(): void
    {
        self::assertEquals(new PersonalData(PersonalDataKind::FreeText), $this->declaration(FixturePerson::class, 'note'));
        self::assertEquals(new PersonalData(), $this->declaration(FixturePerson::class, 'name'));
        self::assertNull($this->declaration(FixturePerson::class, 'code'));
    }

    public function testAColumnOfAnEmbeddableTakesTheInnermostDeclaration(): void
    {
        // The address declares its street, the card its e-mail, and nothing the country code.
        self::assertEquals(new PersonalData(), $this->declaration(FixturePerson::class, 'card.address.street'));
        self::assertEquals(new PersonalData(), $this->declaration(FixturePerson::class, 'card.email'));
        self::assertNull($this->declaration(FixturePerson::class, 'card.address.countryCode'));
        // The record declares the whole embedded value.
        self::assertEquals(new PersonalData(PersonalDataKind::File), $this->declaration(FixturePerson::class, 'stamp.value'));
        self::assertEquals(new PersonalData(), $this->declaration(FixturePerson::class, 'registrationNumber.value'));
        self::assertEquals(new NotPersonalData(), $this->declaration(TestPrice::class, 'price.currency'));
    }

    public function testACustomFieldTakesTheDefaultOfItsKindUnlessItsPropertySaysOtherwise(): void
    {
        self::assertEquals(new PersonalData(PersonalDataKind::FreeText), $this->declaration(FixtureNoteFields::class, 'code'));
        self::assertEquals(new PersonalData(PersonalDataKind::FreeText), $this->declaration(FixtureNoteFields::class, 'longNote'));
        self::assertEquals(new PersonalData(), $this->declaration(FixtureNoteFields::class, 'contact'));
        self::assertEquals(new NotPersonalData(), $this->declaration(FixtureNoteFields::class, 'size'));
        self::assertEquals(new NotPersonalData(), $this->declaration(FixtureNoteFields::class, 'site'));
    }

    /**
     * @param class-string $class
     */
    private function declaration(string $class, string $field): PersonalData|NotPersonalData|null
    {
        return new PersonalDataDeclarations()->of($this->entityManager()->getClassMetadata($class), $field);
    }

    /**
     * The text columns of Foresi's entities, not of the test fixtures.
     *
     * @return list<array{ClassMetadata<object>, string}>
     */
    private function textColumns(): array
    {
        $columns = [];
        foreach ($this->entityManager()->getMetadataFactory()->getAllMetadata() as $metadata) {
            if ($metadata->isMappedSuperclass || $metadata->isEmbeddedClass || str_starts_with($metadata->getName(), 'Foresi\\Tests\\')) {
                continue;
            }
            foreach ($metadata->fieldMappings as $field => $mapping) {
                if (null === $mapping->enumType && \in_array($mapping->type, self::TEXT_TYPES, true) && null === $mapping->inherited) {
                    $columns[] = [$metadata, $field];
                }
            }
        }
        self::assertNotSame([], $columns);

        return $columns;
    }

    /**
     * @return array<string, list<string>>
     */
    private function baseline(): array
    {
        /** @var array<string, list<string>> $baseline */
        $baseline = Yaml::parseFile(self::BASELINE);

        return $baseline;
    }

    private function entityManager(): EntityManagerInterface
    {
        self::bootKernel();

        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
