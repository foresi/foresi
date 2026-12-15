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
 * Passkeys (ADR 0059): a person's WebAuthn credentials, and the random handle
 * their passkeys know them by.
 */
final class Version20261214090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add passkeys and the WebAuthn user handle';
    }

    public function up(Schema $schema): void
    {
        $user = $schema->getTable('app_user');
        $user->addColumn('webauthn_user_handle', Types::STRING, ['length' => 43, 'notnull' => false]);
        $user->addUniqueIndex(['webauthn_user_handle'], 'uniq_app_user_webauthn_user_handle');

        $table = $schema->createTable('passkey');
        $table->addColumn('id', Types::GUID);
        $table->addColumn('user_id', Types::GUID);
        $table->addColumn('name', Types::STRING, ['length' => 80]);
        $table->addColumn('credential_id', Types::STRING, ['length' => 1364]);
        $table->addColumn('public_key', Types::TEXT);
        $table->addColumn('sign_count', Types::BIGINT, ['default' => 0]);
        $table->addColumn('transports', Types::JSON);
        $table->addColumn('aaguid', Types::STRING, ['length' => 36]);
        $table->addColumn('backup_eligible', Types::BOOLEAN);
        $table->addColumn('backup_state', Types::BOOLEAN);
        $table->addColumn('created_at', Types::DATETIME_IMMUTABLE);
        $table->addColumn('last_used_at', Types::DATETIME_IMMUTABLE, ['notnull' => false]);
        $table->addColumn('sign_count_regressed_at', Types::DATETIME_IMMUTABLE, ['notnull' => false]);
        $table->setPrimaryKey(['id']);
        $table->addIndex(['user_id'], 'idx_passkey_user');
        $table->addUniqueIndex(['credential_id'], 'uniq_passkey_credential');
    }

    public function down(Schema $schema): void
    {
        $schema->dropTable('passkey');
        $user = $schema->getTable('app_user');
        $user->dropIndex('uniq_app_user_webauthn_user_handle');
        $user->dropColumn('webauthn_user_handle');
    }
}
