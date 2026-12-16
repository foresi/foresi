<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Work\Infrastructure\Migration;

use Doctrine\DBAL\Connection;
use Doctrine\Migrations\AbstractMigration;
use Doctrine\Migrations\DependencyFactory;
use Doctrine\Migrations\Exception\AbortMigration;
use Doctrine\Migrations\Version\Version;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Foresi\Tests\Shared\Support\NeedsTags;
use Foresi\Work\Migrations\Version20261215120000;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The label tables go a release after their rows became tags (spec 36.18, PR 4); a
 * Foresi without the Tags module that still has labels keeps them, and going down
 * makes the tables again from the tags. Work does not need the Tags module, so a
 * Foresi without it and without labels drops the empty tables as well.
 */
final class DropLabelTablesMigrationTest extends KernelTestCase
{
    use NeedsTags;

    private const string LABEL = '0193a000-0000-7000-8000-000000000001';
    private const string TASK = '0193a000-0000-7000-8000-0000000000a1';
    private const string USER = '0193a000-0000-7000-8000-0000000000ee';

    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get('doctrine.orm.entity_manager');
        $tool = new SchemaTool($this->em);
        $metadata = $this->em->getMetadataFactory()->getAllMetadata();
        $tool->dropSchema($metadata);
        $tool->createSchema($metadata);
        $this->dropLabelTables();
    }

    protected function tearDown(): void
    {
        $this->dropLabelTables();
        parent::tearDown();
    }

    public function testTheLabelTablesGo(): void
    {
        self::needsTags();
        $this->labelTables();
        $this->db()->insert('label', ['id' => self::LABEL, 'name' => 'Urgent', 'colour' => 'red', 'live_name' => 'urgent']);
        $this->db()->insert('task_label', ['id' => self::LABEL, 'task_id' => self::TASK, 'label_id' => self::LABEL]);

        $this->up();

        self::assertFalse($this->exists('label'));
        self::assertFalse($this->exists('task_label'));
    }

    public function testAFirmWithoutThemHasNothingToDrop(): void
    {
        $this->up();

        self::assertFalse($this->exists('label'));
        self::assertFalse($this->exists('task_label'));
    }

    public function testEmptyLabelTablesGoWithoutTheTags(): void
    {
        $this->labelTables();
        $this->withoutTags();

        $this->up();

        self::assertFalse($this->exists('label'));
        self::assertFalse($this->exists('task_label'));
    }

    public function testLabelsThatNeverBecameTagsStay(): void
    {
        $this->labelTables();
        $this->withoutTags();
        $migration = $this->migration();

        $migration->preUp($this->schema());
        $this->db()->insert('label', ['id' => self::LABEL, 'name' => 'Urgent', 'colour' => 'red', 'live_name' => 'urgent']);

        $this->expectException(AbortMigration::class);
        $this->expectExceptionMessageIsOrContains('install the Tags module');
        $migration->preUp($this->schema());
    }

    public function testGoingDownMakesTheLabelsAgainFromTheTags(): void
    {
        self::needsTags();
        $tag = fn (string $id, string $name, string $colour, ?string $deletedAt): int|string => $this->db()->insert('tags_tag', ['id' => $id, 'name' => $name, 'live_name' => null === $deletedAt ? mb_convert_case($name, \MB_CASE_FOLD_SIMPLE) : null, 'colour' => $colour, 'created_at' => '2026-12-01 09:00:00', 'created_by' => self::USER, 'deleted_at' => $deletedAt, 'deleted_by' => null === $deletedAt ? null : self::USER]);
        $tag(self::LABEL, 'Urgent', 'red', null);
        $tag('0193a000-0000-7000-8000-000000000002', 'Key Account', 'blue', null);
        $tag('0193a000-0000-7000-8000-000000000003', 'Old', 'green', '2026-12-02 10:00:00');
        $link = fn (string $id, string $tagId, string $kind, string $record): int|string => $this->db()->insert('tags_link', ['id' => $id, 'tag_id' => $tagId, 'kind' => $kind, 'record_id' => $record, 'created_at' => '2026-12-01 09:00:00', 'created_by' => self::USER]);
        $link('0193a000-0000-7000-8000-00000000a001', self::LABEL, 'task', self::TASK);
        $link('0193a000-0000-7000-8000-00000000a002', '0193a000-0000-7000-8000-000000000002', 'contact', self::TASK);
        $link('0193a000-0000-7000-8000-00000000a003', '0193a000-0000-7000-8000-000000000003', 'task', self::TASK);

        $this->down();

        self::assertSame([
            [self::LABEL, 'Urgent', 'red', 'urgent', null],
            ['0193a000-0000-7000-8000-000000000002', 'Key Account', 'gray', 'key account', null],
            ['0193a000-0000-7000-8000-000000000003', 'Old', 'green', null, '2026-12-02 10:00'],
        ], array_map(static fn (array $row): array => [$row['id'], $row['name'], $row['colour'], $row['live_name'], \is_string($row['deleted_at']) ? substr($row['deleted_at'], 0, 16) : null], $this->db()->fetchAllAssociative('SELECT id, name, colour, live_name, deleted_at FROM label ORDER BY id')));
        self::assertSame([
            ['0193a000-0000-7000-8000-00000000a001', self::TASK, self::LABEL],
            ['0193a000-0000-7000-8000-00000000a003', self::TASK, '0193a000-0000-7000-8000-000000000003'],
        ], array_map(array_values(...), $this->db()->fetchAllAssociative('SELECT id, task_id, label_id FROM task_label ORDER BY id')));
    }

    public function testGoingDownWithoutTheTagsMakesEmptyTables(): void
    {
        $this->withoutTags();

        $this->down();

        self::assertEquals(0, $this->db()->fetchOne('SELECT COUNT(*) FROM label'));
        self::assertEquals(0, $this->db()->fetchOne('SELECT COUNT(*) FROM task_label'));
    }

    private function up(): void
    {
        $migration = $this->migration();
        $from = $this->schema();
        $migration->preUp($from);
        $to = clone $from;
        $migration->up($to);
        $this->apply($from, $to);
        $migration->postUp($to);
    }

    private function down(): void
    {
        $migration = $this->migration();
        $from = $this->schema();
        $to = clone $from;
        $migration->down($to);
        $this->apply($from, $to);
        $migration->postDown($to);
    }

    private function apply(\Doctrine\DBAL\Schema\Schema $from, \Doctrine\DBAL\Schema\Schema $to): void
    {
        foreach ($this->factory()->getSchemaDiffProvider()->getSqlDiffToMigrate($from, $to) as $sql) {
            $this->db()->executeStatement($sql);
        }
    }

    private function schema(): \Doctrine\DBAL\Schema\Schema
    {
        return $this->factory()->getSchemaDiffProvider()->createFromSchema();
    }

    private function migration(): AbstractMigration
    {
        $class = $this->factory()->getMigrationRepository()->getMigration(new Version(Version20261215120000::class))->getMigration()::class;

        return new $class($this->db(), $this->factory()->getLogger());
    }

    private function factory(): DependencyFactory
    {
        /** @var DependencyFactory $factory */
        $factory = self::getContainer()->get('doctrine.migrations.dependency_factory');

        return $factory;
    }

    /**
     * The tables of the labels as the release before left them.
     */
    private function labelTables(): void
    {
        $this->db()->executeStatement('CREATE TABLE label (id VARCHAR(36) NOT NULL, name VARCHAR(60) NOT NULL, colour VARCHAR(16) NOT NULL, live_name VARCHAR(60) DEFAULT NULL, deleted_at TIMESTAMP(0) DEFAULT NULL, deleted_by VARCHAR(36) DEFAULT NULL, PRIMARY KEY (id))');
        $this->db()->executeStatement('CREATE TABLE task_label (id VARCHAR(36) NOT NULL, task_id VARCHAR(36) NOT NULL, label_id VARCHAR(36) NOT NULL, PRIMARY KEY (id), CONSTRAINT fk_task_label_label FOREIGN KEY (label_id) REFERENCES label (id))');
    }

    /**
     * A Foresi without the Tags module: there is no table of tags.
     */
    private function withoutTags(): void
    {
        $this->db()->executeStatement('DROP TABLE IF EXISTS tags_link');
        $this->db()->executeStatement('DROP TABLE IF EXISTS tags_tag');
    }

    private function dropLabelTables(): void
    {
        $this->db()->executeStatement('DROP TABLE IF EXISTS task_label');
        $this->db()->executeStatement('DROP TABLE IF EXISTS label');
    }

    private function exists(string $table): bool
    {
        return $this->db()->createSchemaManager()->tablesExist([$table]);
    }

    private function db(): Connection
    {
        return $this->em->getConnection();
    }
}
