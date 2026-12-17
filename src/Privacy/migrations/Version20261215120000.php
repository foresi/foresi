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
 * The requests of people about their data (ADR 0058), with the state of
 * their export. The person is a contact or a user of the core, named by id.
 */
final class Version20261215120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create the requests of people about their data';
    }

    public function up(Schema $schema): void
    {
        $request = $schema->createTable('privacy_request');
        $request->addColumn('id', Types::GUID);
        $request->addColumn('kind', Types::STRING, ['length' => 16]);
        $request->addColumn('party_id', Types::GUID, ['notnull' => false]);
        $request->addColumn('user_id', Types::GUID, ['notnull' => false]);
        $request->addColumn('received_on', Types::DATE_IMMUTABLE);
        $request->addColumn('due_on', Types::DATE_IMMUTABLE);
        $request->addColumn('extension_months', Types::SMALLINT, ['default' => 0]);
        $request->addColumn('extension_reason', Types::TEXT, ['notnull' => false]);
        $request->addColumn('state', Types::STRING, ['length' => 16]);
        $request->addColumn('closing_note', Types::TEXT, ['notnull' => false]);
        $request->addColumn('closed_at', Types::DATETIME_IMMUTABLE, ['notnull' => false]);
        $request->addColumn('handled_by', Types::GUID, ['notnull' => false]);
        $request->addColumn('created_at', Types::DATETIME_IMMUTABLE);
        $request->addColumn('export_state', Types::STRING, ['length' => 16, 'default' => 'none']);
        $request->addColumn('export_file_key', Types::STRING, ['length' => 255, 'notnull' => false]);
        $request->addColumn('export_started_at', Types::DATETIME_IMMUTABLE, ['notnull' => false]);
        $request->addColumn('export_ready_at', Types::DATETIME_IMMUTABLE, ['notnull' => false]);
        $request->addColumn('export_expires_at', Types::DATETIME_IMMUTABLE, ['notnull' => false]);
        $request->setPrimaryKey(['id']);
        $request->addIndex(['state', 'due_on'], 'idx_privacy_request_state');
        $request->addIndex(['export_state', 'export_expires_at'], 'idx_privacy_request_export');
    }

    public function down(Schema $schema): void
    {
        $schema->dropTable('privacy_request');
    }
}
