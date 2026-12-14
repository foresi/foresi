<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tags\Migrations;

use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Foresi\Shared\Infrastructure\Doctrine\RunsOnlyForReal;

/**
 * The labels of the tasks become tags (spec 36.18, PR 2): each label a tag with
 * the same id, name, colour and trash, each label on a task a link of kind
 * "task" with the same id, so saved views, recurring tasks and links that name
 * them keep working. When and by whom each was made comes from the audit trail,
 * as near as it tells, and the log of a label goes on as the log of its tag; a
 * label of the name of a tag made since goes onto that tag. The label tables stay until the Work module drops them, and a Foresi
 * without them, or that moved them already, has nothing to move. The rows move
 * in postUp(), so a rehearsal would move them for real (RunsOnlyForReal).
 */
final class Version20261214120000 extends AbstractMigration implements RunsOnlyForReal
{
    private const string LABEL = 'Foresi\\Work\\Domain\\Label';
    private const string TAG = \Foresi\Tags\Domain\Tag::class;
    private const string TASK_LABEL = 'Foresi\\Work\\Domain\\TaskLabel';
    private const string TASK_KIND = 'task';

    public function getDescription(): string
    {
        return 'Move the labels of the tasks into the tags';
    }

    public function up(Schema $schema): void
    {
        // The rows move in postUp(): the label tables are not in the Schema (Work hides them).
    }

    public function postUp(Schema $schema): void
    {
        if (!$this->exists('label') || !$this->exists('task_label')) {
            return;
        }
        $now = new \DateTimeImmutable()->format('Y-m-d H:i:s');
        $audit = $this->exists('audit_entry');
        $tagOf = [];
        /** @var list<array{id: string, name: string, colour: string, deleted_at: ?string, deleted_by: ?string}> $labels */
        $labels = $this->connection->fetchAllAssociative('SELECT id, name, colour, deleted_at, deleted_by FROM label ORDER BY id');
        foreach ($labels as $label) {
            $existing = $this->connection->fetchOne('SELECT id FROM tags_tag WHERE id = ?', [$label['id']]);
            if (false !== $existing) {
                $tagOf[$label['id']] = $label['id'];
                continue;
            }
            $name = $this->name($label['name']);
            $live = null === $label['deleted_at'] ? mb_convert_case($name, \MB_CASE_FOLD_SIMPLE) : null;
            if (null !== $live) {
                $same = $this->connection->fetchOne('SELECT id FROM tags_tag WHERE live_name = ?', [$live]);
                if (false !== $same) {
                    $tagOf[$label['id']] = \is_string($same) ? $same : $label['id'];
                    continue;
                }
            }
            [$createdAt, $createdBy] = $audit ? $this->made(self::LABEL, $label['id'], $now) : [$now, null];
            $this->connection->insert('tags_tag', [
                'id' => $label['id'],
                'name' => $name,
                'live_name' => $live,
                'colour' => $label['colour'],
                'created_at' => $createdAt,
                'created_by' => $createdBy,
                'deleted_at' => $label['deleted_at'],
                'deleted_by' => $label['deleted_by'],
            ]);
            $tagOf[$label['id']] = $label['id'];
        }
        /** @var list<array{id: string, task_id: string, label_id: string}> $links */
        $links = $this->connection->fetchAllAssociative('SELECT id, task_id, label_id FROM task_label ORDER BY id');
        foreach ($links as $link) {
            $tagId = $tagOf[$link['label_id']] ?? null;
            if (null === $tagId) {
                continue;
            }
            $taken = $this->connection->fetchOne('SELECT id FROM tags_link WHERE id = ? OR (tag_id = ? AND kind = ? AND record_id = ?)', [$link['id'], $tagId, self::TASK_KIND, $link['task_id']]);
            if (false !== $taken) {
                continue;
            }
            [$createdAt, $createdBy] = $audit ? $this->made(self::TASK_LABEL, $link['id'], $now) : [$now, null];
            $this->connection->insert('tags_link', [
                'id' => $link['id'],
                'tag_id' => $tagId,
                'kind' => self::TASK_KIND,
                'record_id' => $link['task_id'],
                'created_at' => $createdAt,
                'created_by' => $createdBy,
            ]);
        }
        if ($audit) {
            // The log of each label goes on as the log of its tag, so its old names stay known.
            foreach (['entity_class', 'root_class'] as $column) {
                $this->connection->executeStatement(\sprintf('UPDATE audit_entry SET %1$s = ? WHERE %1$s = ?', $column), [self::TAG, self::LABEL]);
            }
        }
    }

    public function down(Schema $schema): void
    {
        // The labels are still there; the tags made from them stay, as tags made since would.
    }

    /**
     * A label's name as a tag takes it: runs of spaces as one, at most 60 characters.
     */
    private function name(string $name): string
    {
        $name = trim((string) preg_replace('/\s+/u', ' ', $name));

        return '' === $name ? '?' : mb_substr($name, 0, 60);
    }

    /**
     * When and by whom a row was made, as its audit trail says; now and nobody when it says nothing.
     *
     * @return array{string, ?string}
     */
    private function made(string $class, string $id, string $now): array
    {
        $row = $this->connection->fetchAssociative("SELECT occurred_at, user_id FROM audit_entry WHERE entity_class = ? AND entity_id = ? AND action = 'created' ORDER BY occurred_at LIMIT 1", [$class, $id]);
        if (false === $row) {
            return [$now, null];
        }

        $at = $row['occurred_at'] ?? null;
        $by = $row['user_id'] ?? null;

        return [\is_string($at) ? $at : $now, \is_string($by) ? $by : null];
    }

    private function exists(string $table): bool
    {
        if ($this->connection->getDatabasePlatform() instanceof SQLitePlatform) {
            return false !== $this->connection->fetchOne("SELECT name FROM sqlite_master WHERE type = 'table' AND name = ?", [$table]);
        }

        return 1 === $this->connection->fetchOne('SELECT CASE WHEN to_regclass(?) IS NULL THEN 0 ELSE 1 END', [$table]);
    }
}
