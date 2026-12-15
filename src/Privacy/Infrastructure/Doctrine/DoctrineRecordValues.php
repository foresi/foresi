<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Privacy\Infrastructure\Doctrine;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Foresi\Audit\Domain\AuditExcluded;
use Foresi\Audit\Infrastructure\Doctrine\AuditValueNormalizer;
use Foresi\Privacy\Contract\RecordValues;
use Foresi\Shared\Contract\Privacy\PersonalData;
use Foresi\Shared\Infrastructure\Privacy\PersonalDataDeclarations;

/**
 * The values of an entity for an export, read from its Doctrine mapping and
 * normalised as the audit log writes them.
 */
final class DoctrineRecordValues implements RecordValues
{
    private ?AuditValueNormalizer $normalizer = null;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly PersonalDataDeclarations $declarations = new PersonalDataDeclarations(),
    ) {
    }

    public function of(object $entity): array
    {
        $metadata = $this->em->getClassMetadata($entity::class);
        $excluded = $this->excludedProperties($metadata);

        $values = [];
        foreach ($metadata->getFieldNames() as $field) {
            if (\in_array(explode('.', $field)[0], $excluded, true) && !$this->declarations->of($metadata, $field) instanceof PersonalData) {
                continue;
            }
            $this->put($values, array_map($this->snakeCase(...), explode('.', $field)), $this->normalizer()->normalize($metadata->getFieldValue($entity, $field), $metadata->getTypeOfField($field) ?? 'string'));
        }
        foreach ($metadata->getAssociationNames() as $association) {
            if (!$metadata->isSingleValuedAssociation($association) || \in_array($association, $excluded, true)) {
                continue;
            }
            $related = $metadata->getFieldValue($entity, $association);
            $id = \is_object($related) ? $this->em->getUnitOfWork()->getSingleIdentifierValue($related) : null;
            $values[$this->snakeCase($association).'_id'] = \is_scalar($id) ? (string) $id : null;
        }

        return $values;
    }

    /**
     * @param array<string, mixed>   $values
     * @param non-empty-list<string> $path
     */
    private function put(array &$values, array $path, mixed $value): void
    {
        $last = array_pop($path);
        $level = &$values;
        foreach ($path as $key) {
            if (!\is_array($level[$key] ?? null)) {
                $level[$key] = [];
            }
            $level = &$level[$key];
        }
        $level[$last] = $value;
    }

    private function snakeCase(string $name): string
    {
        return strtolower((string) preg_replace('/(?<=[a-z0-9])([A-Z])/', '_$1', $name));
    }

    /**
     * @param ClassMetadata<object> $metadata
     *
     * @return list<string>
     */
    private function excludedProperties(ClassMetadata $metadata): array
    {
        $excluded = [];
        for ($class = $metadata->getReflectionClass(); $class instanceof \ReflectionClass; $class = $class->getParentClass()) {
            foreach ($class->getProperties() as $property) {
                if ([] !== $property->getAttributes(AuditExcluded::class)) {
                    $excluded[] = $property->getName();
                }
            }
        }

        return $excluded;
    }

    private function normalizer(): AuditValueNormalizer
    {
        return $this->normalizer ??= new AuditValueNormalizer($this->em->getConnection()->getDatabasePlatform());
    }
}
