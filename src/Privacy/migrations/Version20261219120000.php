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
 * Requests a person files from their profile, and the export an owner shares
 * with them after reviewing it (GDPR Art. 15(4)).
 */
final class Version20261219120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Mark the requests a person files from their profile and the export shared with them';
    }

    public function up(Schema $schema): void
    {
        $request = $schema->getTable('privacy_request');
        $request->addColumn('filed_by_person', Types::BOOLEAN, ['default' => false]);
        $request->addColumn('shared_file_key', Types::STRING, ['length' => 255, 'notnull' => false]);
        $request->addColumn('shared_at', Types::DATETIME_IMMUTABLE, ['notnull' => false]);
        $request->addColumn('shared_by', Types::GUID, ['notnull' => false]);
        $request->addIndex(['user_id'], 'idx_privacy_request_user');
    }

    public function down(Schema $schema): void
    {
        $request = $schema->getTable('privacy_request');
        $request->dropIndex('idx_privacy_request_user');
        $request->dropColumn('shared_by');
        $request->dropColumn('shared_at');
        $request->dropColumn('shared_file_key');
        $request->dropColumn('filed_by_person');
    }
}
