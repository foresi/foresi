<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Timesheet\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;
use Foresi\Shared\Domain\Id;

/**
 * The day a project's unbilled time is to be invoiced, kept beside the project
 * in its time settings. Before, foresi_set_expected_date kept a day of the
 * subject project_unbilled_time in Cash flow, where the forecast never read
 * it: such a day moves here, for a project that still exists.
 */
final class Version20261218100000 extends AbstractMigration
{
    private const string SUBJECT = 'project_unbilled_time';

    public function getDescription(): string
    {
        return 'Keep the day a project\'s unbilled time is to be invoiced';
    }

    public function up(Schema $schema): void
    {
        $schema->getTable('project_time_setting')->addColumn('unbilled_expected_on', Types::DATE_IMMUTABLE, ['notnull' => false]);
    }

    public function postUp(Schema $schema): void
    {
        // A dry run, or an instance without Cash flow, has nothing to move.
        $tables = $this->connection->createSchemaManager();
        if (!$tables->tablesExist(['cash_flow_expected_date']) || !\in_array('unbilled_expected_on', array_keys($tables->listTableColumns('project_time_setting')), true)) {
            return;
        }
        $rows = $this->connection->fetchAllAssociative('SELECT subject_id, expected_on FROM cash_flow_expected_date WHERE subject_type = ?', [self::SUBJECT]);
        foreach ($rows as $row) {
            // The id is text there; only the id of a project that exists moves.
            if (!\is_string($row['subject_id']) || !Id::isValid($row['subject_id']) || false === $this->connection->fetchOne('SELECT id FROM project WHERE id = ?', [$row['subject_id']])) {
                continue;
            }
            $updated = $this->connection->executeStatement('UPDATE project_time_setting SET unbilled_expected_on = ? WHERE project_id = ?', [$row['expected_on'], $row['subject_id']]);
            if (0 === $updated) {
                $this->connection->insert('project_time_setting', ['id' => Id::generate(), 'project_id' => $row['subject_id'], 'budget_counting' => 'all', 'unbilled_expected_on' => $row['expected_on']]);
            }
        }
        $this->connection->executeStatement('DELETE FROM cash_flow_expected_date WHERE subject_type = ?', [self::SUBJECT]);
    }

    public function down(Schema $schema): void
    {
        $schema->getTable('project_time_setting')->dropColumn('unbilled_expected_on');
    }
}
