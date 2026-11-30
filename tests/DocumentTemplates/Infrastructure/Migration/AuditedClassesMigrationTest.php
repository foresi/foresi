<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\DocumentTemplates\Infrastructure\Migration;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use Foresi\DocumentTemplates\Domain\Document;
use Foresi\DocumentTemplates\Domain\DocumentLink;
use Foresi\DocumentTemplates\Domain\DocumentTemplate;
use Foresi\DocumentTemplates\Domain\DocumentType;
use Foresi\DocumentTemplates\Domain\Signer;
use Foresi\DocumentTemplates\Domain\TemplateVersion;
use Foresi\DocumentTemplates\Migrations\Version20261130200000;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * The audit log calls the classes of the documents by the names they have now, as the
 * entity that changed and as the root of it; down names them the old way again.
 */
final class AuditedClassesMigrationTest extends TestCase
{
    private Connection $connection;

    protected function setUp(): void
    {
        require_once \dirname(__DIR__, 4).'/src/DocumentTemplates/migrations/Version20261130200000.php';
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    }

    /**
     * @param class-string $new
     */
    #[DataProvider('classes')]
    public function testTheEntriesTakeTheNewClassAndGoBack(string $old, string $new): void
    {
        $entries = [[$old, $old], [$old, 'Foresi\Work\Domain\Project'], ['Foresi\Example\Domain\Part', $old], ['Foresi\Work\Domain\Task', 'Foresi\Work\Domain\Task']];
        $this->connection->executeStatement('CREATE TABLE audit_entry (id INTEGER, entity_class TEXT, root_class TEXT)');
        foreach ($entries as $id => [$entity, $root]) {
            $this->connection->insert('audit_entry', ['id' => $id, 'entity_class' => $entity, 'root_class' => $root]);
        }

        $this->migration()->postUp(new Schema());
        self::assertSame([[$new, $new], [$new, 'Foresi\Work\Domain\Project'], ['Foresi\Example\Domain\Part', $new], ['Foresi\Work\Domain\Task', 'Foresi\Work\Domain\Task']], $this->entries());

        $this->migration()->postDown(new Schema());
        self::assertSame($entries, $this->entries());
    }

    /**
     * @return iterable<string, array{string, class-string}>
     */
    public static function classes(): iterable
    {
        yield 'Document' => ['Foresi\Documents\Domain\Document', Document::class];
        yield 'DocumentLink' => ['Foresi\Documents\Domain\DocumentLink', DocumentLink::class];
        yield 'DocumentTemplate' => ['Foresi\Documents\Domain\DocumentTemplate', DocumentTemplate::class];
        yield 'DocumentType' => ['Foresi\Documents\Domain\DocumentType', DocumentType::class];
        yield 'Signer' => ['Foresi\Documents\Domain\Signer', Signer::class];
        yield 'TemplateVersion' => ['Foresi\Documents\Domain\TemplateVersion', TemplateVersion::class];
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
