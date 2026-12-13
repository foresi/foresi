<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tags\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;

/**
 * The tags of the firm and their links to records of any kind (spec 36.18).
 * A record is another module's, named by its kind and id, without a foreign key.
 */
final class Version20261213120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create the tags and their links to records';
    }

    public function up(Schema $schema): void
    {
        $tag = $schema->createTable('tags_tag');
        $tag->addColumn('id', Types::GUID);
        $tag->addColumn('name', Types::STRING, ['length' => 60]);
        $tag->addColumn('live_name', Types::STRING, ['length' => 60, 'notnull' => false]);
        $tag->addColumn('colour', Types::STRING, ['length' => 16]);
        $tag->addColumn('created_at', Types::DATETIME_IMMUTABLE);
        $tag->addColumn('created_by', Types::GUID, ['notnull' => false]);
        $tag->addColumn('deleted_at', Types::DATETIME_IMMUTABLE, ['notnull' => false]);
        $tag->addColumn('deleted_by', Types::GUID, ['notnull' => false]);
        $tag->setPrimaryKey(['id']);
        $tag->addUniqueIndex(['live_name'], 'uniq_tags_tag_live_name');
        $tag->addIndex(['deleted_at'], 'idx_tags_tag_deleted');

        $link = $schema->createTable('tags_link');
        $link->addColumn('id', Types::GUID);
        $link->addColumn('tag_id', Types::GUID);
        $link->addColumn('kind', Types::STRING, ['length' => 64]);
        $link->addColumn('record_id', Types::GUID);
        $link->addColumn('created_at', Types::DATETIME_IMMUTABLE);
        $link->addColumn('created_by', Types::GUID, ['notnull' => false]);
        $link->setPrimaryKey(['id']);
        $link->addUniqueIndex(['tag_id', 'kind', 'record_id'], 'uniq_tags_link');
        $link->addIndex(['kind', 'record_id'], 'idx_tags_link_record');
        $link->addForeignKeyConstraint('tags_tag', ['tag_id'], ['id'], ['onDelete' => 'RESTRICT'], 'fk_tags_link_tag');
    }

    public function down(Schema $schema): void
    {
        $schema->dropTable('tags_link');
        $schema->dropTable('tags_tag');
    }
}
