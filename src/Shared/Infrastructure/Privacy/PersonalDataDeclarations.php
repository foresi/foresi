<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Shared\Infrastructure\Privacy;

use Doctrine\ORM\Mapping\ClassMetadata;
use Foresi\Shared\Contract\Field\CustomField;
use Foresi\Shared\Contract\Privacy\NotPersonalData;
use Foresi\Shared\Contract\Privacy\PersonalData;

/**
 * What a mapped field of an entity declares about personal data (ADR 0058):
 * PersonalData, NotPersonalData, or nothing.
 *
 * The property of the field decides first. A column of an embeddable then
 * takes the declaration of the property that embeds it, the innermost first,
 * so an Address can declare its street once for every record that embeds it,
 * and a record can declare a whole embedded value. A custom field without a
 * declaration takes the default of its kind (FieldKind::personalData()).
 *
 * @internal
 */
final class PersonalDataDeclarations
{
    /**
     * @param ClassMetadata<object> $metadata
     */
    public function of(ClassMetadata $metadata, string $field): PersonalData|NotPersonalData|null
    {
        $mapping = $metadata->getFieldMapping($field);
        if (null === $mapping->originalClass || null === $mapping->originalField || null === $mapping->declaredField) {
            return $this->declaredOn(new \ReflectionProperty($mapping->declared ?? $metadata->getName(), $field));
        }

        $declaration = $this->declaredOn(new \ReflectionProperty($mapping->originalClass, $mapping->originalField));
        $path = explode('.', $mapping->declaredField);
        while (null === $declaration && [] !== $path) {
            $embedded = $metadata->embeddedClasses[implode('.', $path)];
            $declaration = $this->declaredOn(null === $embedded->declaredField || null === $embedded->originalField
                ? new \ReflectionProperty($embedded->declared ?? $metadata->getName(), implode('.', $path))
                : new \ReflectionProperty($metadata->embeddedClasses[$embedded->declaredField]->class, $embedded->originalField));
            array_pop($path);
        }

        return $declaration;
    }

    private function declaredOn(\ReflectionProperty $property): PersonalData|NotPersonalData|null
    {
        foreach ([PersonalData::class, NotPersonalData::class] as $attribute) {
            $found = $property->getAttributes($attribute);
            if ([] !== $found) {
                return $found[0]->newInstance();
            }
        }
        $custom = $property->getAttributes(CustomField::class);
        if ([] !== $custom) {
            $kind = $custom[0]->newInstance()->kind->personalData();

            return null === $kind ? new NotPersonalData() : new PersonalData($kind);
        }

        return null;
    }
}
