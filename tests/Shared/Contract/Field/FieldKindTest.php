<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Shared\Contract\Field;

use Foresi\Shared\Contract\Field\FieldKind;
use Foresi\Shared\Contract\Privacy\PersonalDataKind;
use PHPUnit\Framework\TestCase;

final class FieldKindTest extends TestCase
{
    public function testTextsUrlsAndReferencesToPeopleArePersonalDataByDefault(): void
    {
        $personal = [];
        foreach (FieldKind::cases() as $kind) {
            $personal[$kind->value] = $kind->personalData();
        }

        self::assertSame([
            'text' => PersonalDataKind::FreeText,
            'long_text' => PersonalDataKind::FreeText,
            'number' => null,
            'date' => null,
            'datetime' => null,
            'boolean' => null,
            'url' => PersonalDataKind::Identifying,
            'select' => null,
            'multi_select' => null,
            'contact' => PersonalDataKind::Identifying,
            'user' => PersonalDataKind::Identifying,
            'money' => null,
        ], $personal);
    }
}
