<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Shared\Application;

use Foresi\Shared\Application\RecordReferenceSyntax;
use PHPUnit\Framework\TestCase;

final class RecordReferenceSyntaxTest extends TestCase
{
    private const string FIRST = '0198a3c2-7d1e-7a55-9b0c-4f6d2e8a1b33';
    private const string SECOND = '0198a3c2-7d1e-7a55-9b0c-4f6d2e8a1b44';

    public function testTheIdsAreEachOnceInTheOrderOfTheirFirstReferenceAsAList(): void
    {
        $source = \sprintf('- [A](task:%s) and [A again](task:%s) and [B](task:%s) and [C](note:%s)', self::FIRST, strtoupper(self::FIRST), self::SECOND, self::SECOND);

        self::assertSame([self::FIRST, self::SECOND], RecordReferenceSyntax::ids($source, 'task'));
        self::assertSame([self::SECOND], RecordReferenceSyntax::ids($source, 'note'));
        self::assertSame([], RecordReferenceSyntax::ids('Nothing to see', 'task'));
    }
}
