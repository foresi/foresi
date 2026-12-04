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
 * An OAuth client described by a metadata document may prove itself with a JWT
 * signed by its private key (private_key_jwt): how it authenticates, where its
 * public keys are and the keys last read. The jti of each accepted assertion is
 * kept until the assertion expires, so none is accepted twice.
 */
final class Version20261204090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add private_key_jwt client authentication to OAuth clients';
    }

    public function up(Schema $schema): void
    {
        $clients = $schema->getTable('oauth_client');
        $clients->addColumn('token_endpoint_auth_method', Types::STRING, ['length' => 16, 'default' => 'none']);
        $clients->addColumn('signing_alg', Types::STRING, ['length' => 10, 'notnull' => false]);
        $clients->addColumn('jwks_uri', Types::STRING, ['length' => 2048, 'notnull' => false]);
        $clients->addColumn('jwks', Types::JSON, ['notnull' => false, 'platformOptions' => ['jsonb' => true]]);
        $clients->addColumn('jwks_read_at', Types::DATETIME_IMMUTABLE, ['notnull' => false]);

        $assertions = $schema->createTable('oauth_client_assertion');
        $assertions->addColumn('client_id', Types::GUID);
        $assertions->addColumn('jti', Types::STRING, ['length' => 255]);
        $assertions->addColumn('expires_at', Types::DATETIME_IMMUTABLE);
        $assertions->setPrimaryKey(['client_id', 'jti']);
        $assertions->addIndex(['expires_at'], 'idx_oauth_client_assertion_expires');
    }

    public function down(Schema $schema): void
    {
        $schema->dropTable('oauth_client_assertion');
        $clients = $schema->getTable('oauth_client');
        foreach (['token_endpoint_auth_method', 'signing_alg', 'jwks_uri', 'jwks', 'jwks_read_at'] as $column) {
            $clients->dropColumn($column);
        }
    }
}
