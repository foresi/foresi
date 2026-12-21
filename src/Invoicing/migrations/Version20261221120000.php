<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Invoicing\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;

/**
 * Gives an invoice the choice to say on itself that it is paid already, as
 * Fakturoid's "Neplaťte, již uhrazeno": off on every invoice issued before.
 */
final class Version20261221120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'An invoice may say it is paid already';
    }

    public function up(Schema $schema): void
    {
        // Invoicing's baseline makes the table; a reader of the later migrations alone may not have it.
        if (!$schema->hasTable('invoice')) {
            return;
        }
        $schema->getTable('invoice')->addColumn('paid_note', Types::BOOLEAN, ['default' => false]);
    }

    public function down(Schema $schema): void
    {
        $schema->getTable('invoice')->dropColumn('paid_note');
    }
}
