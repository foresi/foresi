<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Identity\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * A person who joined through a sign-in provider has no password (ADR 0060).
 */
final class Version20261217100000 extends AbstractMigration
{
    /**
     * What a person without a password gets on the way back: no hash at all, so no password matches
     * it (the "!" of a locked account in /etc/shadow). They set one with "Forgot password".
     */
    public const string NO_PASSWORD = '!';

    public function getDescription(): string
    {
        return 'Let a person have no password';
    }

    public function up(Schema $schema): void
    {
        $schema->getTable('app_user')->modifyColumn('password_hash', ['notnull' => false]);
    }

    public function down(Schema $schema): void
    {
        // Runs before the column becomes required again: the schema's own statements come after.
        $this->addSql('UPDATE app_user SET password_hash = ? WHERE password_hash IS NULL', [self::NO_PASSWORD]);
        $schema->getTable('app_user')->modifyColumn('password_hash', ['notnull' => true]);
    }
}
