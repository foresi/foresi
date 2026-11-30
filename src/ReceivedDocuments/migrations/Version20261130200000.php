<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\ReceivedDocuments\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Foresi\Shared\Infrastructure\Doctrine\RunsOnlyForReal;
use Foresi\Shared\Infrastructure\Migration\ModuleRename;

/**
 * The audit log calls the entities of the module by their classes of ReceivedDocuments,
 * which were of Foresi\Purchasing before, so that the history of a record tells what
 * happened before the module took its name. Going down names them the old way
 * again.
 */
final class Version20261130200000 extends AbstractMigration implements RunsOnlyForReal
{
    private const string OLD = 'Foresi\Purchasing\Domain';
    private const string NEW = 'Foresi\ReceivedDocuments\Domain';

    private const array CLASSES = [
        'DocumentReading',
        'EvidenceCounter',
        'EvidenceSeries',
        'MailIntake',
        'ReceivedDocument',
        'ReceivedDocumentLine',
        'ReceivedDocumentPayment',
    ];

    public function getDescription(): string
    {
        return 'Name the classes of the received documents in the audit log after the module ReceivedDocuments';
    }

    public function up(Schema $schema): void
    {
        // The rows change in postUp().
    }

    public function postUp(Schema $schema): void
    {
        new ModuleRename($this->connection)->renameAuditedClasses(self::OLD, self::NEW, self::CLASSES);
    }

    public function down(Schema $schema): void
    {
        // The rows change in postDown().
    }

    public function postDown(Schema $schema): void
    {
        new ModuleRename($this->connection)->renameAuditedClasses(self::NEW, self::OLD, self::CLASSES);
    }
}
