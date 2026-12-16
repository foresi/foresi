<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Privacy\Infrastructure\Doctrine;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Foresi\Audit\Application\AuditRedaction;
use Foresi\Audit\Application\RedactableEntry;
use Foresi\Privacy\Application\Erasure\HistoryRedaction;
use Foresi\Privacy\Application\Erasure\RedactedEntry;
use Foresi\Privacy\Contract\Mentions;
use Foresi\Shared\Contract\Privacy\DataSubject;
use Foresi\Shared\Contract\Privacy\PersonalData;
use Foresi\Shared\Contract\Privacy\PersonalDataKind;
use Foresi\Shared\Infrastructure\Privacy\PersonalDataDeclarations;

/**
 * Reads what each field of an entry declares through the mapping of the
 * entity the entry describes; an entity Foresi no longer maps, such as one of
 * a module taken away, loses only the person's names and addresses.
 */
final readonly class DoctrineHistoryRedaction implements HistoryRedaction
{
    public function __construct(
        private AuditRedaction $audit,
        private EntityManagerInterface $em,
        private PersonalDataDeclarations $declarations = new PersonalDataDeclarations(),
    ) {
    }

    public function redact(DataSubject $subject, array $records, array $retained): array
    {
        if ([] === $records) {
            return [];
        }
        $kept = array_flip($retained);
        $redacted = [];
        foreach ($this->audit->entriesOf(array_map(strval(...), array_keys($records))) as $entry) {
            if (isset($kept[$entry->entityId])) {
                continue;
            }
            $about = $records[$entry->entityId] ?? $records[$entry->rootId] ?? false;
            $changes = $this->redacted($subject, $entry, $about);
            $fields = array_keys(array_filter($changes, static fn (array $pair, string $field): bool => $pair !== $entry->changes[$field], \ARRAY_FILTER_USE_BOTH));
            if ([] === $fields) {
                continue;
            }
            $this->audit->redact($entry, $changes);
            $redacted[] = new RedactedEntry($entry->id, $entry->entityClass, $entry->entityId, array_map(strval(...), $fields));
        }

        return $redacted;
    }

    /**
     * @return array<string, array<mixed>>
     */
    private function redacted(DataSubject $subject, RedactableEntry $entry, bool $about): array
    {
        $metadata = $this->metadata($entry->entityClass);
        $changes = [];
        foreach ($entry->changes as $field => $pair) {
            $declared = $about && $metadata instanceof ClassMetadata && $metadata->hasField($field) ? $this->declarations->of($metadata, $field) : null;
            $whole = $declared instanceof PersonalData && PersonalDataKind::FreeText !== $declared->kind;
            $changes[$field] = array_map(static fn (mixed $value): mixed => match (true) {
                null === $value => null,
                $whole => PersonalData::ERASED,
                default => Mentions::replaceIn($subject, $value),
            }, $pair);
        }

        return $changes;
    }

    /**
     * @return ClassMetadata<object>|null
     */
    private function metadata(string $class): ?ClassMetadata
    {
        if (!class_exists($class) || $this->em->getMetadataFactory()->isTransient($class)) {
            return null;
        }

        return $this->em->getClassMetadata($class);
    }
}
