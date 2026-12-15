<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Audit\Application;

use Foresi\Audit\Domain\AuditAction;
use Foresi\Audit\Domain\AuditEntry;
use Foresi\Shared\Application\Field\FieldProperties;
use Foresi\Shared\Application\Field\VisibleFields;
use Foresi\Shared\Contract\Field\FieldDefinition;

/**
 * The audit log of a record as steps a person recognises: the record's own
 * fields that its module names, and its custom fields (ADR 0045) by the label of
 * their definition. A custom field the actor does not see is not named. What
 * other entities keep under the record, such as the time of a project, is left
 * out, but for the links the caller names (linked), such as the tags added to and
 * taken from the record, told by name; and so is a step that would show nothing. Whether the actor may open the
 * record is for the caller to decide, before it asks.
 */
final readonly class RecordHistory
{
    public function __construct(private AuditTrail $trail, private FieldProperties $properties, private VisibleFields $visible)
    {
    }

    /**
     * @param class-string                                                                                                          $class
     * @param array<string, string>                                                                                                 $fields the translation key of the label of each field to tell, by its property
     * @param (\Closure(array<string, array<mixed>> $changes): (string|null))|null                                                  $event  what the changes of the record did to it as a whole
     * @param (\Closure(string $entityClass, array<string, array<mixed>> $changes): (array{name: string, removed: bool}|null))|null $linked
     *                                                                                                                                      what an entry of another entity under the record added to it or took from it, by name; null when it is none of those
     *
     * @return list<HistoryStep> newest first
     */
    public function of(string $class, string $id, array $fields, ?\Closure $event = null, ?\Closure $linked = null): array
    {
        $steps = [];
        foreach (AuditSteps::ofSaves($this->trail->rootHistory($class, $id)) as $group) {
            $step = $this->step($class, $group, $fields, $event, $linked);
            if ($step instanceof HistoryStep) {
                $steps[] = $step;
            }
        }

        return array_reverse($steps);
    }

    /**
     * @param class-string                                                                                                          $class
     * @param non-empty-list<AuditEntry>                                                                                            $group
     * @param array<string, string>                                                                                                 $fields
     * @param (\Closure(array<string, array<mixed>> $changes): (string|null))|null                                                  $event
     * @param (\Closure(string $entityClass, array<string, array<mixed>> $changes): (array{name: string, removed: bool}|null))|null $linked
     */
    private function step(string $class, array $group, array $fields, ?\Closure $event, ?\Closure $linked): ?HistoryStep
    {
        $happened = null;
        $changed = [];
        $links = [[], []];
        foreach ($group as $entry) {
            $changes = $entry->changes();
            $link = $class !== $entry->entityClass() && $linked instanceof \Closure ? $linked($entry->entityClass(), $changes) : null;
            if (null !== $link) {
                $links[$link['removed'] ? 1 : 0][] = $link['name'];
            } elseif ($class !== $entry->entityClass()) {
                $changed = [...$changed, ...$this->customFields($entry)];
            } elseif (AuditAction::Created === $entry->action()) {
                return new HistoryStep($group[0]->occurredAt(), $group[0]->userId(), HistoryStep::CREATED, []);
            } else {
                $happened = $event instanceof \Closure ? $event($changes) ?? $happened : (null);
                $changed = [...$changed, ...array_values(array_intersect_key($fields, $changes))];
            }
        }
        if (null === $happened && [] === $changed && [[], []] === $links) {
            return null;
        }

        return new HistoryStep($group[0]->occurredAt(), $group[0]->userId(), $happened, array_values(array_unique($changed)), $links[0], $links[1]);
    }

    /**
     * @return list<string> the labels of the custom fields of the entry the actor sees
     */
    private function customFields(AuditEntry $entry): array
    {
        $labels = [];
        foreach (array_keys($entry->changes()) as $property) {
            $definition = $this->properties->definitionOf($entry->entityClass(), $property);
            if ($definition instanceof FieldDefinition && $this->visible->definition($definition->record, $definition->key) instanceof FieldDefinition) {
                $labels[] = $definition->label;
            }
        }

        return $labels;
    }
}
