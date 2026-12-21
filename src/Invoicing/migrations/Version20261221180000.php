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
 * Gives an invoice in another currency the day its rate was published on and its
 * rate summaries in the firm's currency, fixed when it is saved. Every invoice
 * issued before is in the firm's currency, so it has neither.
 */
final class Version20261221180000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'An invoice in another currency keeps its rate day and its summaries in the firm\'s currency';
    }

    public function up(Schema $schema): void
    {
        // Invoicing's baseline makes the table; a reader of the later migrations alone may not have it.
        if (!$schema->hasTable('invoice')) {
            return;
        }
        $table = $schema->getTable('invoice');
        $table->addColumn('exchange_rate_date', Types::DATE_IMMUTABLE, ['notnull' => false]);
        $table->addColumn('home_summaries', Types::JSON, ['notnull' => false]);
    }

    public function down(Schema $schema): void
    {
        $table = $schema->getTable('invoice');
        $table->dropColumn('home_summaries');
        $table->dropColumn('exchange_rate_date');
    }
}
