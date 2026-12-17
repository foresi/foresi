<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Work\Migrations;

use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;
use Foresi\Shared\Infrastructure\Doctrine\RunsOnlyForReal;

/**
 * The label tables go (spec 36.18, PR 4). The Tags module moved every label
 * into a tag and every label on a task into a link of kind "task" with the same
 * ids a release ago, and nothing has read the tables since. A Foresi without
 * the Tags module that still has labels never moved them, so it refuses to go
 * on rather than lose them. Going down makes the tables again and fills them
 * from the tags: every tag a label, every tag on a task that label on it, a
 * colour labels never had gray. The rows move in postDown(), so a rehearsal
 * would move them for real (RunsOnlyForReal).
 */
final class Version20261215120000 extends AbstractMigration implements RunsOnlyForReal
{
    private const array LABEL_COLOURS = ['gray', 'green', 'amber', 'red'];

    public function getDescription(): string
    {
        return 'Drop the label tables, whose rows are tags since the last release';
    }

    public function preUp(Schema $schema): void
    {
        $this->abortIf(
            $this->exists('label') && !$this->exists('tags_tag') && false !== $this->connection->fetchOne('SELECT id FROM label LIMIT 1'),
            'The task labels have not moved to tags: install the Tags module (foresi/tags) and migrate, so that its migration moves them, before the label tables go.',
        );
    }

    public function up(Schema $schema): void
    {
        if ($schema->hasTable('task_label')) {
            $schema->dropTable('task_label');
        }
        if ($schema->hasTable('label')) {
            $schema->dropTable('label');
        }
    }

    public function down(Schema $schema): void
    {
        $label = $schema->createTable('label');
        $label->addColumn('id', Types::GUID);
        $label->addColumn('name', Types::STRING, ['length' => 60]);
        $label->addColumn('colour', Types::STRING, ['length' => 16]);
        $label->addColumn('live_name', Types::STRING, ['length' => 60, 'notnull' => false]);
        $label->addColumn('deleted_at', Types::DATETIME_IMMUTABLE, ['notnull' => false]);
        $label->addColumn('deleted_by', Types::GUID, ['notnull' => false]);
        $label->setPrimaryKey(['id']);
        $label->addIndex(['deleted_at'], 'idx_label_deleted');
        $label->addUniqueIndex(['live_name'], 'uniq_label_live_name');

        $link = $schema->createTable('task_label');
        $link->addColumn('id', Types::GUID);
        $link->addColumn('task_id', Types::GUID);
        $link->addColumn('label_id', Types::GUID);
        $link->setPrimaryKey(['id']);
        $link->addIndex(['task_id'], 'idx_c9034bc88db60186');
        $link->addIndex(['label_id'], 'idx_task_label_label');
        $link->addUniqueIndex(['task_id', 'label_id'], 'uniq_task_label');
        $link->addForeignKeyConstraint('label', ['label_id'], ['id'], ['onDelete' => 'RESTRICT'], 'fk_task_label_label');
    }

    public function postDown(Schema $schema): void
    {
        if (!$this->exists('tags_tag') || !$this->exists('tags_link')) {
            return;
        }
        /** @var list<array{id: string, name: string, colour: string, live_name: ?string, deleted_at: ?string, deleted_by: ?string}> $tags */
        $tags = $this->connection->fetchAllAssociative('SELECT id, name, colour, live_name, deleted_at, deleted_by FROM tags_tag ORDER BY id');
        foreach ($tags as $tag) {
            $this->connection->insert('label', [
                'id' => $tag['id'],
                'name' => $tag['name'],
                'colour' => \in_array($tag['colour'], self::LABEL_COLOURS, true) ? $tag['colour'] : 'gray',
                'live_name' => null === $tag['live_name'] ? null : mb_strtolower($tag['name']),
                'deleted_at' => $tag['deleted_at'],
                'deleted_by' => $tag['deleted_by'],
            ]);
        }
        $this->connection->executeStatement("INSERT INTO task_label (id, task_id, label_id) SELECT id, record_id, tag_id FROM tags_link WHERE kind = 'task'");
    }

    private function exists(string $table): bool
    {
        if ($this->connection->getDatabasePlatform() instanceof SQLitePlatform) {
            return false !== $this->connection->fetchOne("SELECT name FROM sqlite_master WHERE type = 'table' AND name = ?", [$table]);
        }

        return 1 === $this->connection->fetchOne('SELECT CASE WHEN to_regclass(?) IS NULL THEN 0 ELSE 1 END', [$table]);
    }
}
