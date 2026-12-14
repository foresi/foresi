<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Tags\Infrastructure\Migration;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Doctrine\Migrations\DependencyFactory;
use Doctrine\Migrations\Version\Version;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Foresi\Audit\Domain\ActorKind;
use Foresi\Audit\Domain\AuditAction;
use Foresi\Audit\Domain\AuditEntry;
use Foresi\Tags\Domain\Tag;
use Foresi\Tags\Domain\TagColour;
use Foresi\Tags\Migrations\Version20261214120000;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The labels of the tasks become tags with the same ids (spec 36.18, PR 2):
 * names, colours, the trash and when and by whom, as near as the audit trail
 * tells; once, however often it runs.
 */
final class LabelsToTagsMigrationTest extends KernelTestCase
{
    private const string LABEL = 'Foresi\\Work\\Domain\\Label';
    private const string TASK_LABEL = 'Foresi\\Work\\Domain\\TaskLabel';
    private const string URGENT = '0193a000-0000-7000-8000-000000000001';
    private const string OLD = '0193a000-0000-7000-8000-000000000002';
    private const string DESIGN = '0193a000-0000-7000-8000-000000000003';
    private const string TASK_A = '0193a000-0000-7000-8000-0000000000a1';
    private const string TASK_B = '0193a000-0000-7000-8000-0000000000b1';
    private const string LINK_A = '0193a000-0000-7000-8000-00000000a001';
    private const string LINK_B = '0193a000-0000-7000-8000-00000000b001';
    private const string LINK_C = '0193a000-0000-7000-8000-00000000c001';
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

    public function testTheLabelsAndTheirTasksBecomeTagsWithTheSameIds(): void
    {
        $this->labelTables();
        $existing = new Tag('Design', TagColour::Blue, new \DateTimeImmutable('2026-10-01 08:00'), null);
        $this->em->persist($existing);
        $this->em->persist(new AuditEntry(self::LABEL, self::URGENT, AuditAction::Created, ['name' => [null, 'Urgent']], self::USER, ActorKind::User, new \DateTimeImmutable('2026-11-12 09:30'), rootClass: self::LABEL, rootId: self::URGENT));
        $this->em->persist(new AuditEntry(self::TASK_LABEL, self::LINK_A, AuditAction::Created, ['label' => [null, self::URGENT]], self::USER, ActorKind::User, new \DateTimeImmutable('2026-11-13 10:00'), rootClass: \Foresi\Work\Domain\Task::class, rootId: self::TASK_A));
        $this->em->flush();
        $label = fn (string $id, string $name, string $colour, ?string $deletedAt, ?string $liveName): int|string => $this->db()->insert('label', ['id' => $id, 'name' => $name, 'colour' => $colour, 'live_name' => $liveName, 'deleted_at' => $deletedAt, 'deleted_by' => null === $deletedAt ? null : self::USER]);
        $label(self::URGENT, 'Urgent', 'red', null, 'urgent');
        $label(self::OLD, 'Old', 'gray', '2026-12-01 12:00:00', null);
        $label(self::DESIGN, 'design', 'green', null, 'design');
        foreach ([[self::LINK_A, self::TASK_A, self::URGENT], [self::LINK_B, self::TASK_A, self::DESIGN], [self::LINK_C, self::TASK_B, self::OLD]] as [$id, $task, $labelId]) {
            $this->db()->insert('task_label', ['id' => $id, 'task_id' => $task, 'label_id' => $labelId]);
        }

        $this->migrate();
        $this->migrate();

        self::assertSame([
            [self::URGENT, 'Urgent', 'urgent', 'red', '2026-11-12 09:30', self::USER, null],
            [self::OLD, 'Old', null, 'gray', null, null, '2026-12-01 12:00'],
            [$existing->id(), 'Design', 'design', 'blue', '2026-10-01 08:00', null, null],
        ], $this->tags([self::URGENT, self::OLD, $existing->id()]), 'a label of the name of a tag made since goes onto it');
        self::assertFalse($this->db()->fetchOne('SELECT id FROM tags_tag WHERE id = ?', [self::DESIGN]));
        self::assertSame([
            [self::LINK_A, self::URGENT, 'task', self::TASK_A, '2026-11-13 10:00', self::USER],
            [self::LINK_B, $existing->id(), 'task', self::TASK_A, null, null],
            [self::LINK_C, self::OLD, 'task', self::TASK_B, null, null],
        ], $this->links());
        self::assertSame(0, $this->rowCount('SELECT COUNT(*) FROM audit_entry WHERE entity_class = ? OR root_class = ?', [self::LABEL, self::LABEL]));
        self::assertSame(1, $this->rowCount('SELECT COUNT(*) FROM audit_entry WHERE entity_class = ? AND root_class = ? AND entity_id = ?', [Tag::class, Tag::class, self::URGENT]), 'the log of a label goes on as the log of its tag');
        self::assertSame(3, $this->rowCount('SELECT COUNT(*) FROM label'), 'the label tables stay until Work drops them');
    }

    public function testAFirmWithoutLabelTablesHasNothingToMove(): void
    {
        $this->migrate();

        self::assertSame(0, $this->rowCount('SELECT COUNT(*) FROM tags_tag'));
    }

    private function migrate(): void
    {
        $migration = $this->migration();
        $migration->up(new Schema());
        self::assertSame([], $migration->getSql(), 'The rows move in postUp(), not as planned statements.');
        $migration->postUp(new Schema());
        $this->em->clear();
    }

    private function migration(): AbstractMigration
    {
        /** @var DependencyFactory $factory */
        $factory = self::getContainer()->get('doctrine.migrations.dependency_factory');
        $class = $factory->getMigrationRepository()->getMigration(new Version(Version20261214120000::class))->getMigration()::class;

        return new $class($this->db(), $factory->getLogger());
    }

    /**
     * The tables of the labels as Work made them, without the keys that tie them to the tasks.
     */
    private function labelTables(): void
    {
        $this->db()->executeStatement('CREATE TABLE label (id VARCHAR(36) NOT NULL, name VARCHAR(60) NOT NULL, colour VARCHAR(16) NOT NULL, live_name VARCHAR(60) DEFAULT NULL, deleted_at TIMESTAMP(0) DEFAULT NULL, deleted_by VARCHAR(36) DEFAULT NULL, PRIMARY KEY (id))');
        $this->db()->executeStatement('CREATE TABLE task_label (id VARCHAR(36) NOT NULL, task_id VARCHAR(36) NOT NULL, label_id VARCHAR(36) NOT NULL, PRIMARY KEY (id))');
    }

    private function dropLabelTables(): void
    {
        $this->db()->executeStatement('DROP TABLE IF EXISTS task_label');
        $this->db()->executeStatement('DROP TABLE IF EXISTS label');
    }

    /**
     * @param list<string> $ids
     *
     * @return list<array{string, string, ?string, string, ?string, ?string, ?string}> id, name, live name, colour, created (null when it is the migration's now), by, deleted
     */
    private function tags(array $ids): array
    {
        $rows = [];
        foreach ($ids as $id) {
            $row = $this->db()->fetchAssociative('SELECT id, name, live_name, colour, created_at, created_by, deleted_at FROM tags_tag WHERE id = ?', [$id]);
            self::assertIsArray($row, $id);
            $rows[] = [$this->string($row['id']), $this->string($row['name']), $this->text($row['live_name']), $this->string($row['colour']), $this->audited($row['created_at']), $this->text($row['created_by']), $this->minute($row['deleted_at'])];
        }

        return $rows;
    }

    /**
     * @return list<array{string, string, string, string, ?string, ?string}> id, tag, kind, record, created (null when it is the migration's now), by
     */
    private function links(): array
    {
        return array_map(fn (array $row): array => [$this->string($row['id']), $this->string($row['tag_id']), $this->string($row['kind']), $this->string($row['record_id']), $this->audited($row['created_at']), $this->text($row['created_by'])], $this->db()->fetchAllAssociative('SELECT id, tag_id, kind, record_id, created_at, created_by FROM tags_link ORDER BY id'));
    }

    /**
     * A moment from the audit trail or the existing tag as minutes, null when it is today, the moment of the migration.
     */
    private function audited(mixed $value): ?string
    {
        $minute = $this->minute($value);

        return null !== $minute && str_starts_with($minute, new \DateTimeImmutable()->format('Y-m-d')) ? null : $minute;
    }

    private function minute(mixed $value): ?string
    {
        return \is_string($value) ? substr($value, 0, 16) : null;
    }

    /**
     * @param list<string> $parameters
     */
    private function rowCount(string $sql, array $parameters = []): int
    {
        $count = $this->db()->fetchOne($sql, $parameters);
        self::assertTrue(\is_int($count) || \is_string($count) && ctype_digit($count), $sql);

        return (int) $count;
    }

    private function string(mixed $value): string
    {
        self::assertIsString($value);

        return $value;
    }

    private function text(mixed $value): ?string
    {
        return \is_string($value) ? $value : null;
    }

    private function db(): Connection
    {
        return $this->em->getConnection();
    }
}
