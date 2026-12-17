<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Party\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;

/**
 * A contact restricted on the person's erasure request while records the law
 * keeps name it (GDPR Art. 18): since when, and its last day.
 */
final class Version20261217140000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Restrict a contact while the records the law keeps name it';
    }

    public function up(Schema $schema): void
    {
        $party = $schema->getTable('party');
        $party->addColumn('restricted_at', Types::DATETIME_IMMUTABLE, ['notnull' => false]);
        $party->addColumn('restricted_until', Types::DATE_IMMUTABLE, ['notnull' => false]);
    }

    public function down(Schema $schema): void
    {
        $party = $schema->getTable('party');
        $party->dropColumn('restricted_at');
        $party->dropColumn('restricted_until');
    }
}
