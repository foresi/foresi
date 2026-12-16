<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Timesheet\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;

/**
 * The hourly rate of a person moves from Identity's membership to Timesheet,
 * which bills time at it (ADR 0061). The rates are copied; the membership keeps
 * its columns for one release, unused, and a later release drops them.
 *
 * Going down drops the table: the membership still has the rates it had when
 * this ran, without the changes made since.
 */
final class Version20261216090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Keep the hourly rate of a person in Timesheet, copied from the membership';
    }

    public function up(Schema $schema): void
    {
        $table = $schema->createTable('person_hourly_rate');
        $table->addColumn('id', Types::GUID);
        $table->addColumn('membership_id', Types::GUID);
        $table->addColumn('hourly_rate_minor', Types::BIGINT);
        $table->addColumn('hourly_rate_currency', Types::STRING, ['length' => 3, 'fixed' => true]);
        $table->setPrimaryKey(['id']);
        $table->addUniqueIndex(['membership_id'], 'uniq_bc0614341fb354cd');
        $table->addForeignKeyConstraint('membership', ['membership_id'], ['id'], ['onDelete' => 'CASCADE'], 'fk_person_hourly_rate_membership');
    }

    public function postUp(Schema $schema): void
    {
        // Copied once the table exists, the same on SQLite and PostgreSQL; a rate takes the membership's id as its own.
        $this->connection->executeStatement(
            'INSERT INTO person_hourly_rate (id, membership_id, hourly_rate_minor, hourly_rate_currency)'
            .' SELECT id, id, hourly_rate_minor, hourly_rate_currency FROM membership'
            .' WHERE hourly_rate_minor IS NOT NULL AND hourly_rate_currency IS NOT NULL',
        );
    }

    public function down(Schema $schema): void
    {
        $schema->dropTable('person_hourly_rate');
    }
}
