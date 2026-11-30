<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Country\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;

/**
 * The Peppol electronic address of a contact, two custom fields of it: one nullable
 * column per field.
 */
final class Version20261130090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create the Peppol address of a contact';
    }

    public function up(Schema $schema): void
    {
        $table = $schema->createTable('country_contact_peppol_address');
        $table->addColumn('id', Types::GUID);
        $table->addColumn('peppol_scheme', Types::STRING, ['length' => 4, 'notnull' => false]);
        $table->addColumn('peppol_id', Types::STRING, ['length' => 130, 'notnull' => false]);
        $table->setPrimaryKey(['id']);
    }

    public function down(Schema $schema): void
    {
        $schema->dropTable('country_contact_peppol_address');
    }
}
