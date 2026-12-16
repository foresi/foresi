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
 * Whether a sign-in provider's own multi-factor sign-in counts here (ADR 0060), off for every provider.
 */
final class Version20261216100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add the trust in a sign-in provider\'s multi-factor sign-in';
    }

    public function up(Schema $schema): void
    {
        $schema->getTable('sign_in_provider')->addColumn('trusts_provider_mfa', Types::BOOLEAN, ['default' => false]);
    }

    public function down(Schema $schema): void
    {
        $schema->getTable('sign_in_provider')->dropColumn('trusts_provider_mfa');
    }
}
