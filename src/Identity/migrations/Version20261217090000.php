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
 * The link that sets a forgotten password: the SHA-256 of its secret and when it stops working.
 */
final class Version20261217090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add the link that sets a forgotten password';
    }

    public function up(Schema $schema): void
    {
        $table = $schema->getTable('app_user');
        $table->addColumn('password_reset_token_hash', Types::STRING, ['length' => 64, 'notnull' => false]);
        $table->addColumn('password_reset_expires_at', Types::DATETIME_IMMUTABLE, ['notnull' => false]);
        $table->addIndex(['password_reset_token_hash'], 'idx_app_user_password_reset_token');
    }

    public function down(Schema $schema): void
    {
        $table = $schema->getTable('app_user');
        $table->dropIndex('idx_app_user_password_reset_token');
        $table->dropColumn('password_reset_expires_at');
        $table->dropColumn('password_reset_token_hash');
    }
}
