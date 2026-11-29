<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Invoicing\Infrastructure\Migration;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use Foresi\Invoicing\Migrations\Version20261129120000;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * The one payment code a send kept becomes a list of that one QR Platba+F code;
 * a send without one gets an empty list. Down puts the first code back.
 */
final class PaymentCodesMigrationTest extends TestCase
{
    private const string SPAYD = 'SPD*1.0*ACC:CZ6508000000192000145399*AM:1210.00*CC:CZK*X-INV:SID%2A1.0%2AID:20260001';

    private Connection $connection;

    protected function setUp(): void
    {
        require_once \dirname(__DIR__, 4).'/src/Invoicing/migrations/Version20261129120000.php';
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->connection->executeStatement('CREATE TABLE invoice_send (id TEXT PRIMARY KEY, payment_code TEXT NULL, payment_codes TEXT NULL)');
        $this->connection->insert('invoice_send', ['id' => 's1', 'payment_code' => self::SPAYD]);
        $this->connection->insert('invoice_send', ['id' => 's2', 'payment_code' => null]);
    }

    public function testEachStoredCodeBecomesAListOfOneQrPlatbaCode(): void
    {
        $this->migration()->postUp(new Schema());

        self::assertSame([
            [['format' => 'spayd', 'payload' => self::SPAYD, 'caption' => 'QR Platba+F']],
            [],
        ], array_map(static fn (mixed $codes): mixed => \is_string($codes) ? json_decode($codes, true) : $codes, $this->connection->fetchFirstColumn('SELECT payment_codes FROM invoice_send ORDER BY id')));
    }

    public function testDownPutsTheFirstCodeBack(): void
    {
        $this->migration()->postUp(new Schema());
        $this->connection->executeStatement('UPDATE invoice_send SET payment_code = NULL');
        $this->migration()->preDown(new Schema());

        self::assertSame([self::SPAYD, null], $this->connection->fetchFirstColumn('SELECT payment_code FROM invoice_send ORDER BY id'));
    }

    private function migration(): Version20261129120000
    {
        return new Version20261129120000($this->connection, new NullLogger());
    }
}
