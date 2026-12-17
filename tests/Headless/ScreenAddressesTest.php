<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Headless;

use Foresi\Banking\Application\PaymentPairing;
use Foresi\Contacts\Integration\Import\ImportedContacts;
use Foresi\Import\Contract\ImportedRecords;
use Foresi\Shared\Infrastructure\Http\ScreenUrls;
use Foresi\Tests\Shared\Support\ScreenAddress;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Where one business module gives another the address of its screen, the address is
 * null on an installation without Ui and nothing fails (ADR 0061). The Headless set of
 * the module subsets runs this with every module but Ui; the integration tests of each
 * pair run there too and check the addresses of Margin's documents and templates.
 */
final class ScreenAddressesTest extends KernelTestCase
{
    private const string ID = '0192f1a4-0000-7000-8000-000000000001';

    public function testAScreenAddressIsNullWithoutTheScreen(): void
    {
        self::bootKernel();
        $urls = self::getContainer()->get(ScreenUrls::class);

        self::assertNull($urls->of('app_no_such_screen'));
        self::assertSame(ScreenAddress::of('/invoices/'.self::ID), $urls->of('app_invoice_show', ['id' => self::ID]));
    }

    public function testThePaymentPairingOfInvoicingGivesTheInvoicesPage(): void
    {
        self::bootKernel();

        self::assertSame(ScreenAddress::of('/invoices/'.self::ID), self::getContainer()->get(PaymentPairing::class)->documentUrl(self::ID));
    }

    public function testTheImportsGiveTheirSummaryPage(): void
    {
        self::bootKernel();
        $records = self::getContainer()->get(ImportedRecords::class);

        self::assertSame(ScreenAddress::of('/imports/'.self::ID), $records->summaryUrl(self::ID));
        self::assertSame(ScreenAddress::of('/imports/'.self::ID), new ImportedContacts($records)->summaryUrl(self::ID));
    }
}
