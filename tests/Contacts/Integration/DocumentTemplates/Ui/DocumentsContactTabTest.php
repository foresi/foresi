<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Contacts\Integration\DocumentTemplates\Ui;

use Foresi\Contacts\Contract\ContactTabs;
use Foresi\Contacts\Integration\DocumentTemplates\Ui\DocumentsContactTab;
use Foresi\Shared\Domain\Id;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The Documents tab, a screen: only in the tabs of a contact.
 */
final class DocumentsContactTabTest extends KernelTestCase
{
    #[Test]
    public function theDocumentsTabIsOnlyAContactTab(): void
    {
        $tab = self::getContainer()->get(DocumentsContactTab::class);

        self::assertSame([], [...$tab->items('invoice.tabs', ['contactId' => Id::generate()])]);
        self::assertSame([], [...$tab->items(ContactTabs::SLOT, [])]);
        self::assertCount(1, [...$tab->items(ContactTabs::SLOT, ['contactId' => Id::generate()])]);
    }
}
