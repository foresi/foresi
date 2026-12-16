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
 * The second step of the tags of a recurring task: the ids are in tag_ids, so
 * it is required and label_ids goes. Going down copies them back in postDown()
 * (RunsOnlyForReal).
 */
final class Version20261214120001 extends AbstractMigration implements RunsOnlyForReal
{
    public function getDescription(): string
    {
        return 'Drop the labels of recurring tasks, now named as tags';
    }

    public function up(Schema $schema): void
    {
        $table = $schema->getTable('recurring_task');
        $table->dropColumn('label_ids');
        $table->modifyColumn('tag_ids', ['notnull' => true]);
    }

    public function down(Schema $schema): void
    {
        $table = $schema->getTable('recurring_task');
        $table->addColumn('label_ids', Types::JSON, ['notnull' => false]);
        $table->modifyColumn('tag_ids', ['notnull' => false]);
    }

    public function postDown(Schema $schema): void
    {
        $this->connection->executeStatement('UPDATE recurring_task SET label_ids = tag_ids');
    }
}
