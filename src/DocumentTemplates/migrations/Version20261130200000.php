<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\DocumentTemplates\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Foresi\Shared\Infrastructure\Doctrine\RunsOnlyForReal;
use Foresi\Shared\Infrastructure\Migration\ModuleRename;

/**
 * The audit log calls the entities of the module by their classes of DocumentTemplates,
 * which were of Foresi\Documents before, so that the history of a record tells what
 * happened before the module took its name. Going down names them the old way
 * again.
 */
final class Version20261130200000 extends AbstractMigration implements RunsOnlyForReal
{
    private const string OLD = 'Foresi\Documents\Domain';
    private const string NEW = 'Foresi\DocumentTemplates\Domain';

    private const array CLASSES = [
        'Document',
        'DocumentLink',
        'DocumentTemplate',
        'DocumentType',
        'Signer',
        'TemplateVersion',
    ];

    public function getDescription(): string
    {
        return 'Name the classes of the document templates in the audit log after the module DocumentTemplates';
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
