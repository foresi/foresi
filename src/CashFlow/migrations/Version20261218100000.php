<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\CashFlow\Migrations;

use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;

/**
 * The forecast settings of the firm, one row: when unbilled time is assumed
 * to be invoiced if its project gives no day.
 */
final class Version20261218100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Keep the forecast settings of the firm';
    }

    public function up(Schema $schema): void
    {
        $table = $schema->createTable('cash_flow_setting');
        $table->addColumn('id', Types::GUID);
        $table->addColumn('one_row', Types::BOOLEAN, ['default' => true]);
        $table->addColumn('unbilled_time_default', Types::STRING, ['length' => 16, 'default' => 'none']);
        $table->setPrimaryKey(['id']);
        $table->addUniqueIndex(['one_row'], 'uniq_cash_flow_setting_one_row');
    }

    /**
     * On PostgreSQL a check keeps the one row; SQLite cannot add a check to a table, so there the unique index alone does.
     */
    public function postUp(Schema $schema): void
    {
        // A dry run creates no table to check.
        if (!$this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform
            || !$this->connection->createSchemaManager()->tablesExist(['cash_flow_setting'])) {
            return;
        }
        $this->connection->executeStatement('ALTER TABLE cash_flow_setting ADD CONSTRAINT chk_cash_flow_setting_one_row CHECK (one_row)');
    }

    public function down(Schema $schema): void
    {
        $schema->dropTable('cash_flow_setting');
    }
}
