<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Privacy\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;

/**
 * The erasures that ran (ADR 0064), by the id of their line in the erasure
 * ledger file, so that the erasures a restored database lacks are applied
 * again.
 */
final class Version20261218120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Record each erasure that ran by the id of its line in the erasure ledger';
    }

    public function up(Schema $schema): void
    {
        $run = $schema->createTable('privacy_erasure_run');
        $run->addColumn('id', Types::GUID);
        $run->addColumn('request_id', Types::GUID);
        $run->addColumn('kind', Types::STRING, ['length' => 16]);
        $run->addColumn('party_ids', Types::JSON);
        $run->addColumn('user_ids', Types::JSON);
        $run->addColumn('ran_at', Types::DATETIME_IMMUTABLE);
        $run->addColumn('replayed_at', Types::DATETIME_IMMUTABLE, ['notnull' => false]);
        $run->setPrimaryKey(['id']);
        $run->addIndex(['request_id'], 'idx_privacy_erasure_run_request');
    }

    public function down(Schema $schema): void
    {
        $schema->dropTable('privacy_erasure_run');
    }
}
