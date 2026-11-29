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
 * Drops the one payment code of a send, once Version20261129120000 has copied it
 * into payment_codes, which every send now has. Going down gives the table the
 * column again, which Version20261129120000 going down fills.
 */
final class Version20261129120001 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Drop the single payment code of a send';
    }

    public function up(Schema $schema): void
    {
        // Invoicing's baseline makes the table; a reader of the later migrations alone may not have it.
        if (!$schema->hasTable('invoice_send')) {
            return;
        }
        $send = $schema->getTable('invoice_send');
        $send->dropColumn('payment_code');
        $send->modifyColumn('payment_codes', ['notnull' => true]);
    }

    public function down(Schema $schema): void
    {
        $send = $schema->getTable('invoice_send');
        $send->addColumn('payment_code', Types::TEXT, ['notnull' => false]);
        $send->modifyColumn('payment_codes', ['notnull' => false]);
    }
}
