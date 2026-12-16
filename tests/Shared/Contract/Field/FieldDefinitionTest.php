<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Shared\Contract\Field;

use Foresi\Shared\Contract\Field\FieldDefinition;
use Foresi\Shared\Contract\Field\FieldKind;
use Foresi\Shared\Contract\Privacy\NotPersonalData;
use Foresi\Shared\Contract\Privacy\PersonalData;
use Foresi\Shared\Contract\Privacy\PersonalDataKind;
use PHPUnit\Framework\TestCase;

/**
 * A custom field is personal data as its property declares, else as its kind says.
 */
final class FieldDefinitionTest extends TestCase
{
    public function testWhatThePropertyDeclaresWinsOverTheKind(): void
    {
        self::assertSame(PersonalDataKind::Identifying, $this->field(FieldKind::Text, new PersonalData())->personalData());
        self::assertSame(PersonalDataKind::FreeText, $this->field(FieldKind::Url, new PersonalData(PersonalDataKind::FreeText))->personalData());
        self::assertNull($this->field(FieldKind::Url, new NotPersonalData())->personalData());
    }

    public function testAnUndeclaredFieldFollowsItsKind(): void
    {
        self::assertSame(PersonalDataKind::FreeText, $this->field(FieldKind::Text, null)->personalData());
        self::assertSame(PersonalDataKind::Identifying, $this->field(FieldKind::Url, null)->personalData());
        self::assertNull($this->field(FieldKind::Boolean, null)->personalData());
    }

    private function field(FieldKind $kind, PersonalData|NotPersonalData|null $privacy): FieldDefinition
    {
        return new FieldDefinition('test_fields_value', 'test_record', $kind, 'test.field.value', [], 'test-fields', privacy: $privacy);
    }
}
