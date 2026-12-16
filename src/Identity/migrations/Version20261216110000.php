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
 * When a user's account was erased on the person's request (ADR 0058).
 */
final class Version20261216110000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add the time a user was erased';
    }

    public function up(Schema $schema): void
    {
        $schema->getTable('app_user')->addColumn('erased_at', Types::DATETIME_IMMUTABLE, ['notnull' => false]);
    }

    public function down(Schema $schema): void
    {
        $schema->getTable('app_user')->dropColumn('erased_at');
    }
}
