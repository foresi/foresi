<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Identity\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;

/**
 * Sign-in providers and the accounts at them that people link (ADR 0060).
 */
final class Version20261215090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add sign-in providers and linked external identities';
    }

    public function up(Schema $schema): void
    {
        $provider = $schema->createTable('sign_in_provider');
        $provider->addColumn('id', Types::GUID);
        $provider->addColumn('name', Types::STRING, ['length' => 80]);
        $provider->addColumn('kind', Types::STRING, ['length' => 16]);
        $provider->addColumn('discovery_url', Types::STRING, ['length' => 255]);
        $provider->addColumn('issuer', Types::STRING, ['length' => 255]);
        $provider->addColumn('client_id', Types::STRING, ['length' => 255]);
        $provider->addColumn('client_secret_sealed', Types::TEXT);
        $provider->addColumn('enabled', Types::BOOLEAN);
        $provider->addColumn('created_at', Types::DATETIME_IMMUTABLE);
        $provider->setPrimaryKey(['id']);
        $provider->addUniqueIndex(['issuer'], 'uniq_sign_in_provider_issuer');

        $identity = $schema->createTable('external_identity');
        $identity->addColumn('id', Types::GUID);
        $identity->addColumn('user_id', Types::GUID);
        $identity->addColumn('provider_id', Types::GUID);
        $identity->addColumn('issuer', Types::STRING, ['length' => 255]);
        $identity->addColumn('subject', Types::STRING, ['length' => 255]);
        $identity->addColumn('tenant_id', Types::STRING, ['length' => 64, 'notnull' => false]);
        $identity->addColumn('email_at_link', Types::STRING, ['length' => 255, 'notnull' => false]);
        $identity->addColumn('linked_at', Types::DATETIME_IMMUTABLE);
        $identity->addColumn('last_used_at', Types::DATETIME_IMMUTABLE, ['notnull' => false]);
        $identity->setPrimaryKey(['id']);
        $identity->addIndex(['user_id'], 'idx_external_identity_user');
        $identity->addIndex(['provider_id'], 'idx_external_identity_provider');
        $identity->addUniqueIndex(['issuer', 'subject'], 'uniq_external_identity_subject');
    }

    public function down(Schema $schema): void
    {
        $schema->dropTable('external_identity');
        $schema->dropTable('sign_in_provider');
    }
}
