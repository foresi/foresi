<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Moneta\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;

/**
 * Remembers that the owners were told a token stopped working, so the mail goes out once.
 */
final class Version20261207110000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add the flag of the warning that a MONETA token stopped working';
    }

    public function up(Schema $schema): void
    {
        $schema->getTable('moneta_connection')->addColumn('warned_broken', Types::BOOLEAN, ['default' => false]);
    }

    public function down(Schema $schema): void
    {
        $schema->getTable('moneta_connection')->dropColumn('warned_broken');
    }
}
