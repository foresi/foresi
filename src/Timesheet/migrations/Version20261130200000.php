<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Timesheet\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Foresi\Shared\Infrastructure\Doctrine\RunsOnlyForReal;
use Foresi\Shared\Infrastructure\Migration\ModuleRename;

/**
 * The audit log calls the time entries and the budget changes of a project by
 * their classes of Timesheet, which were Work's before, so that what was done
 * with them before they moved stays in their history. Going down names them the
 * old way again.
 */
final class Version20261130200000 extends AbstractMigration implements RunsOnlyForReal
{
    private const string OLD = 'Foresi\Work\Domain';
    private const string NEW = 'Foresi\Timesheet\Domain';

    private const array CLASSES = [
        'ProjectBudgetChange',
        'TimeEntry',
    ];

    public function getDescription(): string
    {
        return 'Name the classes of the time in the audit log after the module timesheet';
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
