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
 * A send keeps every payment code of its PDF (payment_codes, a JSON list of
 * {format, payload, caption}) instead of one. Every code stored so far is a QR
 * Platba+F code, so each becomes a list of that one; a send without a code an
 * empty list. Version20261129120001 then drops payment_code.
 *
 * Going down puts the first code of each send back into payment_code, which
 * Version20261129120001 going down gave the table again, and drops the list.
 */
final class Version20261129120000 extends AbstractMigration
{
    /** What a code stored before this migration is. */
    public const string FORMAT = 'spayd';
    public const string CAPTION = 'QR Platba+F';

    public function getDescription(): string
    {
        return 'Keep every payment code of a send';
    }

    public function up(Schema $schema): void
    {
        // Invoicing's baseline makes the table; a reader of the later migrations alone may not have it.
        if (!$schema->hasTable('invoice_send')) {
            return;
        }
        $schema->getTable('invoice_send')->addColumn('payment_codes', Types::JSON, ['notnull' => false]);
    }

    public function postUp(Schema $schema): void
    {
        // Row by row in PHP, so the JSON is the same on SQLite and PostgreSQL.
        foreach ($this->connection->fetchAllAssociative('SELECT id, payment_code FROM invoice_send') as $row) {
            $code = $row['payment_code'];
            $codes = \is_string($code) && '' !== $code ? [['format' => self::FORMAT, 'payload' => $code, 'caption' => self::CAPTION]] : [];
            $this->connection->update('invoice_send', ['payment_codes' => json_encode($codes, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE)], ['id' => $row['id']]);
        }
    }

    public function preDown(Schema $schema): void
    {
        foreach ($this->connection->fetchAllAssociative('SELECT id, payment_codes FROM invoice_send') as $row) {
            $codes = \is_string($row['payment_codes']) ? json_decode($row['payment_codes'], true, 4, \JSON_THROW_ON_ERROR) : [];
            $payload = \is_array($codes) && \is_array($codes[0] ?? null) && \is_string($codes[0]['payload'] ?? null) ? $codes[0]['payload'] : null;
            $this->connection->update('invoice_send', ['payment_code' => $payload], ['id' => $row['id']]);
        }
    }

    public function down(Schema $schema): void
    {
        $schema->getTable('invoice_send')->dropColumn('payment_codes');
    }
}
