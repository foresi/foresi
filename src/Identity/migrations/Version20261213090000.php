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
 * When a person's password was last found in no known breach at sign-in. It is
 * checked again after 30 days; every password is due at its next sign-in.
 */
final class Version20261213090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add the time a password was last checked against known breaches';
    }

    public function up(Schema $schema): void
    {
        $schema->getTable('app_user')->addColumn('password_checked_at', Types::DATETIME_IMMUTABLE, ['notnull' => false]);
    }

    public function down(Schema $schema): void
    {
        $schema->getTable('app_user')->dropColumn('password_checked_at');
    }
}
