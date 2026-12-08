<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Work\Contract;

use Foresi\Work\Contract\ProjectTrashSection;
use PHPUnit\Framework\Attributes\IgnoreDeprecations;
use PHPUnit\Framework\TestCase;

final class ProjectTrashSectionTest extends TestCase
{
    #[IgnoreDeprecations]
    public function testASectionWithoutAListWithViewsIsADeprecatedPlainTable(): void
    {
        $this->expectUserDeprecationMessageMatches('/without its table is deprecated since module API 3\.10/');
        self::assertNull(new ProjectTrashSection('time', 'Time', [], [], 'token')->table);
    }

    public function testASectionWeighsNothingUnlessGivenAWeight(): void
    {
        self::assertSame(0, new ProjectTrashSection('time', 'Time', [], [], 'token', table: ['rows' => []])->weight);
    }
}
