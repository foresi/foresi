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
 * The erasure of a person's data (ADR 0058): when a request carried it out
 * and by whom, and what it did with each record, ids only.
 */
final class Version20261216120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Record the erasure of a person\'s data, record by record';
    }

    public function up(Schema $schema): void
    {
        $request = $schema->getTable('privacy_request');
        $request->addColumn('erased_at', Types::DATETIME_IMMUTABLE, ['notnull' => false]);
        $request->addColumn('erased_by', Types::GUID, ['notnull' => false]);

        $record = $schema->createTable('privacy_erased_record');
        $record->addColumn('id', Types::GUID);
        $record->addColumn('request_id', Types::GUID);
        $record->addColumn('module', Types::STRING, ['length' => 64]);
        $record->addColumn('record', Types::STRING, ['length' => 64]);
        $record->addColumn('record_id', Types::STRING, ['length' => 64]);
        $record->addColumn('result', Types::STRING, ['length' => 16]);
        $record->addColumn('retained_until', Types::DATE_IMMUTABLE, ['notnull' => false]);
        $record->addColumn('legal_basis', Types::STRING, ['length' => 255, 'notnull' => false]);
        $record->addColumn('erased_at', Types::DATETIME_IMMUTABLE);
        $record->setPrimaryKey(['id']);
        $record->addIndex(['request_id'], 'idx_privacy_erased_record_request');
        $record->addIndex(['result', 'retained_until'], 'idx_privacy_erased_record_retained');
    }

    public function down(Schema $schema): void
    {
        $schema->dropTable('privacy_erased_record');
        $request = $schema->getTable('privacy_request');
        $request->dropColumn('erased_at');
        $request->dropColumn('erased_by');
    }
}
