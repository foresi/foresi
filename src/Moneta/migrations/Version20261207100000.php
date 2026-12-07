<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Moneta\Migrations;

use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;

/**
 * The tables of the MONETA connector: the connections (a sealed read-only token each)
 * and the accounts their tokens see.
 */
final class Version20261207100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create the tables of MONETA connections and accounts';
    }

    public function up(Schema $schema): void
    {
        $connection = $schema->createTable('moneta_connection');
        $connection->addColumn('id', Types::GUID);
        $connection->addColumn('label', Types::STRING, ['length' => 100]);
        $connection->addColumn('token_sealed', Types::TEXT);
        $connection->addColumn('expires_at', Types::DATETIME_IMMUTABLE, ['notnull' => false]);
        $connection->addColumn('state', Types::STRING, ['length' => 16]);
        $connection->addColumn('last_checked_at', Types::DATETIME_IMMUTABLE, ['notnull' => false]);
        $connection->addColumn('last_error', Types::STRING, ['length' => 255, 'notnull' => false]);
        $connection->addColumn('warned_14', Types::BOOLEAN, ['default' => false]);
        $connection->addColumn('warned_3', Types::BOOLEAN, ['default' => false]);
        $connection->addColumn('connected_by', Types::STRING, ['length' => 64]);
        $connection->addColumn('connected_at', Types::DATETIME_IMMUTABLE);
        $connection->setPrimaryKey(['id']);

        $account = $schema->createTable('moneta_account');
        $account->addColumn('id', Types::GUID);
        $account->addColumn('connection_id', Types::GUID);
        $account->addColumn('moneta_account_id', Types::STRING, ['length' => 64]);
        $account->addColumn('iban', Types::STRING, ['length' => 34]);
        $account->addColumn('currency', Types::STRING, ['length' => 3]);
        $account->addColumn('product', Types::STRING, ['length' => 255, 'notnull' => false]);
        $account->addColumn('owner_name', Types::STRING, ['length' => 255, 'notnull' => false]);
        $account->addColumn('sync_enabled', Types::BOOLEAN, ['default' => false]);
        $account->addColumn('first_day', Types::DATE_IMMUTABLE, ['notnull' => false]);
        $account->addColumn('synced_through', Types::DATE_IMMUTABLE, ['notnull' => false]);
        $account->addColumn('last_polled_at', Types::DATETIME_IMMUTABLE, ['notnull' => false]);
        $account->addColumn('last_success_at', Types::DATETIME_IMMUTABLE, ['notnull' => false]);
        $account->addColumn('last_error', Types::STRING, ['length' => 255, 'notnull' => false]);
        $account->addColumn('unseen', Types::BOOLEAN, ['default' => false]);
        $account->setPrimaryKey(['id']);
        $account->addUniqueIndex(['connection_id', 'moneta_account_id'], 'uniq_moneta_account_connection_account');
        $account->addIndex(['connection_id'], 'idx_fb19d407dd03f01');
        $account->addForeignKeyConstraint('moneta_connection', ['connection_id'], ['id'], ['onDelete' => 'CASCADE'], 'fk_moneta_account_connection');
    }

    /**
     * One IBAN syncs through one connection: the use case checks it, and on PostgreSQL a
     * partial unique index is the backstop. The mapping cannot say it (SQLite does not report
     * the predicate of an index back), so it is made here, like the checks of other tables.
     */
    public function postUp(Schema $schema): void
    {
        // A dry run creates no table to index.
        if (!$this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform
            || !$this->connection->createSchemaManager()->tablesExist(['moneta_account'])) {
            return;
        }
        $this->connection->executeStatement('CREATE UNIQUE INDEX uniq_moneta_account_syncing_iban ON moneta_account (iban) WHERE sync_enabled');
    }

    public function down(Schema $schema): void
    {
        $schema->dropTable('moneta_account');
        $schema->dropTable('moneta_connection');
    }
}
