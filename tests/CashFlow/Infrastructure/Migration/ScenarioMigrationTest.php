<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\CashFlow\Infrastructure\Migration;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Doctrine\Migrations\DependencyFactory;
use Doctrine\Migrations\Version\Version;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Foresi\CashFlow\Domain\PlannedItem;
use Foresi\CashFlow\Migrations\Version20261211120000;
use Foresi\CashFlow\Migrations\Version20261211120001;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The scenarios arrive with one main scenario that every existing planned
 * item belongs to, so no forecast changes (ADR 0055).
 */
final class ScenarioMigrationTest extends KernelTestCase
{
    private const string ID = '01937f4e-0000-7000-8000-000000000001';

    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get('doctrine.orm.entity_manager');
        $tool = new SchemaTool($this->em);
        $metadata = $this->em->getMetadataFactory()->getAllMetadata();
        $tool->dropSchema($metadata);
        $tool->createSchema($metadata);
    }

    public function testEveryExistingItemGoesIntoOneMainScenarioWithNoNameOfItsOwn(): void
    {
        $this->connection()->executeStatement('DROP TABLE cash_flow_scenario');
        $this->connection()->executeStatement('ALTER TABLE cash_flow_planned_item DROP COLUMN scenario_ids');
        $this->connection()->insert('cash_flow_planned_item', [
            'id' => self::ID, 'direction' => 'out', 'name' => 'Office rent', 'category' => 'rent', 'amount_minor' => 1_000_000, 'currency' => 'CZK',
            'counterparty_id' => null, 'first_on' => '2026-11-20', 'recurrence_unit' => 'month', 'recurrence_every' => 1, 'last_day_of_month' => 0,
            'recurrence_end' => 'never', 'end_on' => null, 'end_after' => null, 'included' => 1, 'skipped_on' => '[]', 'vat_mode' => 'none', 'vat_rate' => null,
            'match_account' => null, 'match_variable_symbol' => null, 'match_tolerance_minor' => null, 'created_at' => '2026-11-01 10:00:00',
        ]);

        $first = $this->migration(Version20261211120000::class);
        $this->migrate($first, static fn (AbstractMigration $migration, Schema $schema) => $migration->up($schema));
        $first->postUp(new Schema());
        $first->postUp(new Schema());
        $this->migrate($this->migration(Version20261211120001::class), static fn (AbstractMigration $migration, Schema $schema) => $migration->up($schema));

        $rows = $this->connection()->fetchAllAssociative('SELECT id, name, position, main FROM cash_flow_scenario');
        self::assertCount(1, $rows, 'Run twice, it makes one main scenario.');
        self::assertNull($rows[0]['name']);
        self::assertEquals(0, $rows[0]['position']);
        self::assertTrue((bool) $rows[0]['main']);
        $item = $this->em->find(PlannedItem::class, self::ID);
        self::assertInstanceOf(PlannedItem::class, $item);
        self::assertSame([$rows[0]['id']], $item->scenarioIds());
        $columns = array_filter($this->connection()->createSchemaManager()->introspectTableColumnsByUnquotedName('cash_flow_planned_item'), static fn (\Doctrine\DBAL\Schema\Column $column): bool => 'scenario_ids' === $column->getName());
        self::assertCount(1, $columns);
        self::assertTrue(reset($columns)->getNotnull());
    }

    public function testDownDropsTheScenarios(): void
    {
        $this->migrate($this->migration(Version20261211120001::class), static fn (AbstractMigration $migration, Schema $schema) => $migration->down($schema));
        $this->migrate($this->migration(Version20261211120000::class), static fn (AbstractMigration $migration, Schema $schema) => $migration->down($schema));

        $manager = $this->connection()->createSchemaManager();
        self::assertFalse($manager->tablesExist(['cash_flow_scenario']));
        self::assertNotContains('scenario_ids', array_map(static fn (\Doctrine\DBAL\Schema\Column $column): string => $column->getName(), $manager->introspectTableColumnsByUnquotedName('cash_flow_planned_item')));
    }

    /**
     * Applies what the migration changes in the schema to the database.
     *
     * @param \Closure(AbstractMigration, Schema): void $change
     */
    private function migrate(AbstractMigration $migration, \Closure $change): void
    {
        $manager = $this->connection()->createSchemaManager();
        $from = $manager->introspectSchema();
        $to = clone $from;
        $change($migration, $to);
        foreach ($this->connection()->getDatabasePlatform()->getAlterSchemaSQL($manager->createComparator()->compareSchemas($from, $to)) as $sql) {
            $this->connection()->executeStatement($sql);
        }
    }

    /**
     * Loaded by Doctrine from the module's migrations directory, as a deploy loads it.
     *
     * @param class-string<AbstractMigration> $version
     */
    private function migration(string $version): AbstractMigration
    {
        /** @var DependencyFactory $factory */
        $factory = self::getContainer()->get('doctrine.migrations.dependency_factory');
        $class = $factory->getMigrationRepository()->getMigration(new Version($version))->getMigration()::class;

        return new $class($this->connection(), $factory->getLogger());
    }

    private function connection(): Connection
    {
        return $this->em->getConnection();
    }
}
