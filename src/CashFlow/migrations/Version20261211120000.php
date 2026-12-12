<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\CashFlow\Migrations;

use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;
use Foresi\Shared\Domain\Id;

/**
 * The scenarios of the plan (ADR 0055). The instance gets one, the main one,
 * with no name of its own, so it shows as the main plan in the person's
 * language until someone renames it, and every planned item belongs to it:
 * no forecast changes. The next migration makes the scenarios of an item
 * required once every item has them.
 */
final class Version20261211120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create the scenarios of Cash flow and put every planned item in the main one';
    }

    public function up(Schema $schema): void
    {
        $table = $schema->createTable('cash_flow_scenario');
        $table->addColumn('id', Types::GUID);
        $table->addColumn('name', Types::STRING, ['length' => 60, 'notnull' => false]);
        $table->addColumn('position', Types::SMALLINT);
        $table->addColumn('main', Types::BOOLEAN);
        $table->addColumn('created_at', Types::DATETIME_IMMUTABLE);
        $table->setPrimaryKey(['id']);

        $schema->getTable('cash_flow_planned_item')->addColumn('scenario_ids', Types::JSON, ['notnull' => false]);
    }

    public function postUp(Schema $schema): void
    {
        // A dry run creates no table to fill.
        if (!$this->connection->createSchemaManager()->tablesExist(['cash_flow_scenario'])) {
            return;
        }
        $main = $this->connection->fetchOne('SELECT id FROM cash_flow_scenario WHERE main = ?', [true], [ParameterType::BOOLEAN]);
        if (!\is_string($main)) {
            $main = Id::generate();
            $this->connection->executeStatement(
                'INSERT INTO cash_flow_scenario (id, name, position, main, created_at) VALUES (?, NULL, 0, ?, ?)',
                [$main, true, new \DateTimeImmutable()],
                [ParameterType::STRING, ParameterType::BOOLEAN, Types::DATETIME_IMMUTABLE],
            );
        }
        $this->connection->executeStatement(
            'UPDATE cash_flow_planned_item SET scenario_ids = ? WHERE scenario_ids IS NULL',
            [[$main]],
            [Types::JSON],
        );
    }

    public function down(Schema $schema): void
    {
        $schema->getTable('cash_flow_planned_item')->dropColumn('scenario_ids');
        $schema->dropTable('cash_flow_scenario');
    }
}
