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
 * The record of the audit entries an erasure redacted (ADR 0062): the entry,
 * its entity and the fields replaced, ids and names only.
 */
final class Version20261217120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Record the audit entries the erasure of a person\'s data redacted';
    }

    public function up(Schema $schema): void
    {
        $erasure = $schema->createTable('privacy_erasure');
        $erasure->addColumn('id', Types::GUID);
        $erasure->addColumn('request_id', Types::GUID);
        $erasure->addColumn('audit_entry_id', Types::GUID);
        $erasure->addColumn('entity_class', Types::STRING, ['length' => 255]);
        $erasure->addColumn('entity_id', Types::STRING, ['length' => 64]);
        $erasure->addColumn('fields', Types::JSON);
        $erasure->addColumn('erased_at', Types::DATETIME_IMMUTABLE);
        $erasure->addColumn('erased_by', Types::GUID, ['notnull' => false]);
        $erasure->setPrimaryKey(['id']);
        $erasure->addIndex(['request_id'], 'idx_privacy_erasure_request');
        $erasure->addIndex(['audit_entry_id'], 'idx_privacy_erasure_entry');
    }

    public function down(Schema $schema): void
    {
        $schema->dropTable('privacy_erasure');
    }
}
