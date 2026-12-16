<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\CashFlow\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Every planned item has its scenarios now (Version20261211120000), so they
 * are required: an item in no scenario has an empty list, never none.
 */
final class Version20261211120001 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Require the scenarios of a planned item';
    }

    public function up(Schema $schema): void
    {
        $schema->getTable('cash_flow_planned_item')->modifyColumn('scenario_ids', ['notnull' => true]);
    }

    public function down(Schema $schema): void
    {
        $schema->getTable('cash_flow_planned_item')->modifyColumn('scenario_ids', ['notnull' => false]);
    }
}
