<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Privacy\Infrastructure\Doctrine;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Foresi\Privacy\Contract\Mentions;
use Foresi\Privacy\Contract\PersonalValues;
use Foresi\Shared\Contract\Privacy\DataSubject;
use Foresi\Shared\Contract\Privacy\PersonalData;
use Foresi\Shared\Contract\Privacy\PersonalDataKind;
use Foresi\Shared\Infrastructure\Privacy\PersonalDataDeclarations;

/**
 * Erases the declared personal values of an entity through its Doctrine
 * mapping. An embedded value object, often immutable, is built again with
 * the erased values rather than changed.
 */
final readonly class DoctrinePersonalValues implements PersonalValues
{
    private const array TEXT = [Types::STRING, Types::TEXT, Types::ASCII_STRING, 'citext'];

    private const array JSON = [Types::JSON, 'jsonb', Types::SIMPLE_ARRAY];

    public function __construct(
        private EntityManagerInterface $em,
        private PersonalDataDeclarations $declarations = new PersonalDataDeclarations(),
    ) {
    }

    public function erase(object $entity, DataSubject $subject, array $keep = []): array
    {
        $files = [];
        $this->change($entity, function (string $field, PersonalData $declared, mixed $value, ClassMetadata $metadata) use ($subject, &$files): mixed {
            return match ($declared->kind) {
                PersonalDataKind::Identifying => $this->identifying($metadata, $field, $value),
                PersonalDataKind::FreeText => $this->mentions($subject, $value),
                PersonalDataKind::File => $this->file($value, $files),
            };
        }, $keep);

        return $files;
    }

    public function eraseMentions(object $entity, DataSubject $subject): bool
    {
        return $this->change($entity, fn (string $field, PersonalData $declared, mixed $value): mixed => PersonalDataKind::FreeText === $declared->kind ? $this->mentions($subject, $value) : $value);
    }

    /**
     * @param \Closure(string, PersonalData, mixed, ClassMetadata<object>): mixed $erased
     * @param list<string>                                                        $keep
     */
    private function change(object $entity, \Closure $erased, array $keep = []): bool
    {
        // A record only referenced so far, such as through another's relation, is read before its values.
        $this->em->initializeObject($entity);
        $metadata = $this->em->getClassMetadata($entity::class);
        $changed = false;
        /** @var array<string, array<string, mixed>> $embedded the new values of an embedded object's fields, by its path */
        $embedded = [];
        foreach ($metadata->getFieldNames() as $field) {
            $declared = $this->declarations->of($metadata, $field);
            if (!$declared instanceof PersonalData || \in_array(explode('.', $field)[0], $keep, true)) {
                continue;
            }
            $value = $metadata->getFieldValue($entity, $field);
            $new = $erased($field, $declared, $value, $metadata);
            if ($new === $value) {
                continue;
            }
            $changed = true;
            if (str_contains($field, '.')) {
                $embedded[substr($field, 0, (int) strrpos($field, '.'))][substr($field, (int) strrpos($field, '.') + 1)] = $new;
            } else {
                $metadata->setFieldValue($entity, $field, $new);
            }
        }
        // The deepest first, so an embedded object inside another is built before its holder.
        uksort($embedded, static fn (string $a, string $b): int => substr_count($b, '.') <=> substr_count($a, '.'));
        foreach ($embedded as $path => $values) {
            $this->rebuild($entity, $path, $values);
        }

        return $changed;
    }

    /**
     * @param ClassMetadata<object> $metadata
     */
    private function identifying(ClassMetadata $metadata, string $field, mixed $value): mixed
    {
        if (null === $value) {
            return null;
        }
        $mapping = $metadata->getFieldMapping($field);
        if (\in_array($mapping->type, self::TEXT, true) && \is_string($value)) {
            if (true === $mapping->nullable && null !== $mapping->length && $mapping->length < mb_strlen(PersonalData::ERASED)) {
                return null;
            }

            return mb_substr(PersonalData::ERASED, 0, $mapping->length ?? mb_strlen(PersonalData::ERASED));
        }
        if (true === $mapping->nullable) {
            return null;
        }
        if (\in_array($mapping->type, self::JSON, true)) {
            return [];
        }

        return $value;
    }

    private function mentions(DataSubject $subject, mixed $value): mixed
    {
        return Mentions::replaceIn($subject, $value);
    }

    /**
     * @param list<string> $files
     */
    private function file(mixed $value, array &$files): mixed
    {
        if (\is_string($value) && '' !== $value) {
            $files[] = $value;
        }

        return $value;
    }

    /**
     * Builds the embedded object at the path again with the new values, and
     * puts it where the old one was.
     *
     * @param array<string, mixed> $values by the embedded object's property
     */
    private function rebuild(object $entity, string $path, array $values): void
    {
        $segments = explode('.', $path);
        $holder = $entity;
        foreach (\array_slice($segments, 0, -1) as $segment) {
            $holder = new \ReflectionProperty($holder, $segment)->getValue($holder);
            if (!\is_object($holder)) {
                return;
            }
        }
        $property = new \ReflectionProperty($holder, end($segments));
        $old = $property->getValue($holder);
        if (!\is_object($old)) {
            return;
        }
        $class = new \ReflectionClass($old);
        $new = $class->newInstanceWithoutConstructor();
        for ($level = $class; $level instanceof \ReflectionClass; $level = $level->getParentClass()) {
            foreach ($level->getProperties() as $field) {
                if ($field->isStatic() || !$field->isInitialized($old) && !\array_key_exists($field->getName(), $values)) {
                    continue;
                }
                if (!$field->isInitialized($new)) {
                    $field->setValue($new, \array_key_exists($field->getName(), $values) ? $values[$field->getName()] : $field->getValue($old));
                }
            }
        }
        $this->set($holder, $property, $new);
    }

    private function set(object $holder, \ReflectionProperty $property, mixed $value): void
    {
        if ($property->isReadOnly() && $property->isInitialized($holder)) {
            // A readonly property set once already: Doctrine's own hydration path is the only other writer.
            throw new \LogicException(\sprintf('%s::$%s is readonly; its module erases it itself.', $property->getDeclaringClass()->getName(), $property->getName()));
        }
        $property->setValue($holder, $value);
    }
}
