<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\ReceivedDocuments\Infrastructure\Migration;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use Foresi\ReceivedDocuments\Domain\DocumentReading;
use Foresi\ReceivedDocuments\Domain\EvidenceCounter;
use Foresi\ReceivedDocuments\Domain\EvidenceSeries;
use Foresi\ReceivedDocuments\Domain\MailIntake;
use Foresi\ReceivedDocuments\Domain\ReceivedDocument;
use Foresi\ReceivedDocuments\Domain\ReceivedDocumentLine;
use Foresi\ReceivedDocuments\Domain\ReceivedDocumentPayment;
use Foresi\ReceivedDocuments\Migrations\Version20261130200000;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * The audit log calls the classes of the received documents by the names they have now, as the
 * entity that changed and as the root of it; down names them the old way again.
 */
final class AuditedClassesMigrationTest extends TestCase
{
    private Connection $connection;

    protected function setUp(): void
    {
        require_once \dirname(__DIR__, 4).'/src/ReceivedDocuments/migrations/Version20261130200000.php';
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    }

    /**
     * @param class-string $new
     */
    #[DataProvider('classes')]
    public function testTheEntriesTakeTheNewClassAndGoBack(string $old, string $new): void
    {
        $entries = [[$old, $old], [$old, 'Acme\Example\Domain\Root'], ['Acme\Example\Domain\Part', $old], ['Acme\Example\Domain\Other', 'Acme\Example\Domain\Other']];
        $this->connection->executeStatement('CREATE TABLE audit_entry (id INTEGER, entity_class TEXT, root_class TEXT)');
        foreach ($entries as $id => [$entity, $root]) {
            $this->connection->insert('audit_entry', ['id' => $id, 'entity_class' => $entity, 'root_class' => $root]);
        }

        $this->migration()->postUp(new Schema());
        self::assertSame([[$new, $new], [$new, 'Acme\Example\Domain\Root'], ['Acme\Example\Domain\Part', $new], ['Acme\Example\Domain\Other', 'Acme\Example\Domain\Other']], $this->entries());

        $this->migration()->postDown(new Schema());
        self::assertSame($entries, $this->entries());
    }

    /**
     * @return iterable<string, array{string, class-string}>
     */
    public static function classes(): iterable
    {
        yield 'DocumentReading' => ['Foresi\Purchasing\Domain\DocumentReading', DocumentReading::class];
        yield 'EvidenceCounter' => ['Foresi\Purchasing\Domain\EvidenceCounter', EvidenceCounter::class];
        yield 'EvidenceSeries' => ['Foresi\Purchasing\Domain\EvidenceSeries', EvidenceSeries::class];
        yield 'MailIntake' => ['Foresi\Purchasing\Domain\MailIntake', MailIntake::class];
        yield 'ReceivedDocument' => ['Foresi\Purchasing\Domain\ReceivedDocument', ReceivedDocument::class];
        yield 'ReceivedDocumentLine' => ['Foresi\Purchasing\Domain\ReceivedDocumentLine', ReceivedDocumentLine::class];
        yield 'ReceivedDocumentPayment' => ['Foresi\Purchasing\Domain\ReceivedDocumentPayment', ReceivedDocumentPayment::class];
    }

    private function migration(): Version20261130200000
    {
        return new Version20261130200000($this->connection, new NullLogger());
    }

    /**
     * @return list<list<mixed>>
     */
    private function entries(): array
    {
        return array_map(array_values(...), $this->connection->fetchAllAssociative('SELECT entity_class, root_class FROM audit_entry ORDER BY id'));
    }
}
