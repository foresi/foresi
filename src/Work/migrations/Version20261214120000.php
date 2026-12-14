<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Work\Migrations;

use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;
use Foresi\Shared\Infrastructure\Doctrine\RunsOnlyForReal;

/**
 * Tasks carry tags of the Tags module instead of labels (spec 36.18, PR 2). A
 * recurring task names its tags by the ids its labels had, which the tags keep;
 * the second step drops the old column. The label tables stay until they are
 * dropped (PR 4), out of the Schema, and no longer hold a task back from being
 * deleted for good. The ids are copied in postUp(), so a rehearsal would copy
 * them for real (RunsOnlyForReal).
 */
final class Version20261214120000 extends AbstractMigration implements RunsOnlyForReal
{
    public function getDescription(): string
    {
        return 'Name the tags of a recurring task, and let a task go without its labels';
    }

    public function up(Schema $schema): void
    {
        $schema->getTable('recurring_task')->addColumn('tag_ids', Types::JSON, ['notnull' => false]);
    }

    public function postUp(Schema $schema): void
    {
        $this->connection->executeStatement('UPDATE recurring_task SET tag_ids = label_ids');
        if ($this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
            // SQLite does not hold a key to its word, so only PostgreSQL has one to let go.
            $this->connection->executeStatement('ALTER TABLE IF EXISTS task_label DROP CONSTRAINT IF EXISTS fk_task_label_task');
        }
    }

    public function down(Schema $schema): void
    {
        $schema->getTable('recurring_task')->dropColumn('tag_ids');
    }
}
