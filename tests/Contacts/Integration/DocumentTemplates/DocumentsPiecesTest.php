<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Contacts\Integration\DocumentTemplates;

use Foresi\Contacts\Integration\DocumentTemplates\AddressLines;
use Foresi\Party\Domain\Address;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The small pieces Party gives Documents: an address line by line. The
 * Documents tab is tested with the screens (Ui).
 */
final class DocumentsPiecesTest extends KernelTestCase
{
    #[Test]
    public function anAddressIsTrimmedLineByLineAndSkipsEmptyLines(): void
    {
        self::assertSame(
            [['line' => 'Example Street 1'], ['line' => '100 00 Example City'], ['line' => 'CZ']],
            AddressLines::of(new Address(' Example Street 1 ', 'Example City ', ' 100 00', ' CZ ')),
        );
        self::assertSame([['line' => 'CZ']], AddressLines::of(new Address(' ', '', '', 'CZ')));
    }
}
