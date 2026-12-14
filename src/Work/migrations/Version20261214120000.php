<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Work\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;
use Foresi\Shared\Infrastructure\Doctrine\RunsOnlyForReal;

/**
 * Tasks carry tags of the Tags module instead of labels (spec 36.18, PR 2). A
 * recurring task names its tags by the ids its labels had, which the tags keep;
 * the second step drops the old column. The label tables stay until they are
 * dropped (PR 4), and a label on a task no longer holds the task back from being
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
        $labels = $schema->getTable('task_label');
        foreach ($labels->getForeignKeys() as $key) {
            if ('task' === $key->getForeignTableName()) {
                $labels->removeForeignKey($key->getName());
            }
        }
    }

    public function postUp(Schema $schema): void
    {
        $this->connection->executeStatement('UPDATE recurring_task SET tag_ids = label_ids');
    }

    public function down(Schema $schema): void
    {
        $schema->getTable('recurring_task')->dropColumn('tag_ids');
        $schema->getTable('task_label')->addForeignKeyConstraint('task', ['task_id'], ['id'], ['onDelete' => 'RESTRICT'], 'fk_task_label_task');
    }
}
