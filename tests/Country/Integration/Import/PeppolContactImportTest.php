<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Country\Integration\Import;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Foresi\Audit\Application\AuditCorrelation;
use Foresi\Import\Application\Target\TargetRegistry;
use Foresi\Import\Contract\FieldDefinition;
use Foresi\Import\Contract\ImportTarget;
use Foresi\Import\Contract\RowError;
use Foresi\Import\Contract\WriteResult;
use Foresi\Import\Domain\NormalisationOptions;
use Foresi\Import\Domain\ValueNormaliser;
use Foresi\Party\Contract\Field\ContactExtension;
use Foresi\Shared\Contract\Field\Fields;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Translation\LocaleSwitcher;

/**
 * The Peppol address of a contact in the contacts' import and export.
 */
final class PeppolContactImportTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private ImportTarget $target;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get('doctrine.orm.entity_manager');
        $tool = new SchemaTool($this->em);
        $metadata = $this->em->getMetadataFactory()->getAllMetadata();
        $tool->dropSchema($metadata);
        $tool->createSchema($metadata);
        self::getContainer()->get(LocaleSwitcher::class)->setLocale('en');
        $this->target = self::getContainer()->get(TargetRegistry::class)->get('party');
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function schemes(): iterable
    {
        yield 'a code of digits' => ['9929', '9929'];
        yield 'a code with a leading zero' => ['0088', '0088'];
        yield 'an English label' => ['Czechia, VAT number (9929)', '9929'];
        yield 'a Czech label' => ['Česko, DIČ (9929)', '9929'];
    }

    #[DataProvider('schemes')]
    public function testARowWritesTheAddressAndTheExportGivesItBack(string $cell, string $scheme): void
    {
        $id = $this->create(['display_name' => 'Example Company', 'custom_country_peppol_scheme' => $cell, 'custom_country_peppol_id' => '1548079098355'])->id;
        $this->em->flush();
        $this->em->clear();

        $fields = self::getContainer()->get(Fields::class);
        $this->assertInstanceOf(Fields::class, $fields);
        self::assertSame($scheme, $fields->value(ContactExtension::RECORD, $id, 'country_peppol_scheme'));
        self::assertSame('1548079098355', $fields->value(ContactExtension::RECORD, $id, 'country_peppol_id'));
        $row = [...$this->target->export([$id])][0];
        self::assertStringEndsWith('('.$scheme.')', (string) $row['custom_country_peppol_scheme']);
        self::assertSame('1548079098355', $row['custom_country_peppol_id']);
    }

    public function testASchemeTheListHasNotIsARowError(): void
    {
        self::assertInstanceOf(RowError::class, new ValueNormaliser()->normalise($this->fields()['custom_country_peppol_scheme'], '0037', new NormalisationOptions()));
    }

    /**
     * @param array<string, string> $row
     */
    private function create(array $row): WriteResult
    {
        $fields = $this->fields();
        $values = [];
        foreach ($row as $key => $text) {
            $value = new ValueNormaliser()->normalise($fields[$key], $text, new NormalisationOptions());
            self::assertNotInstanceOf(RowError::class, $value, $key);
            $values[$key] = $value;
        }
        self::assertSame([], $this->target->validate($values));

        return self::getContainer()->get(AuditCorrelation::class)->within('import:1', fn (): WriteResult => $this->target->create($values));
    }

    /**
     * @return array<string, FieldDefinition>
     */
    private function fields(): array
    {
        $fields = [];
        foreach ($this->target->fields() as $field) {
            $fields[$field->key] = $field;
        }

        return $fields;
    }
}
