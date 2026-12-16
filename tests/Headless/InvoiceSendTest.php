<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Headless;

use Foresi\Invoicing\Application\MailAttachment;
use Foresi\Shared\Infrastructure\Http\ScreenUrls;
use Foresi\Tests\Invoicing\Application\SendingTestCase;
use Foresi\Tests\Shared\Support\ScreenAddress;

/**
 * An invoice e-mailed with or without the screens, which have the page its link
 * opens: with them the mail links it, without them it carries the PDF, which the
 * installation draws without the screens too (ADR 0061).
 */
final class InvoiceSendTest extends SendingTestCase
{
    protected bool $linked = false;

    public function testTheMailLinksThePageOrCarriesTheDrawnPdf(): void
    {
        $invoice = $this->issue->issue($this->input());
        $send = $this->sent($invoice, ['body' => "Dear customer,\nthe invoice: {link}"]);

        $this->worker->run();

        $messages = $this->gateway->messages();
        self::assertCount(1, $messages);
        $message = $messages[0];
        self::assertSame('sent', $this->row($send->id())['status']);
        if (ScreenAddress::installed()) {
            self::assertSame([], $message->attachments);
            self::assertStringContainsString($this->linkOf($send->id()), $message->text);

            return;
        }
        self::assertNull(self::getContainer()->get(ScreenUrls::class)->of('app_document_link', ['token' => 'x']));
        self::assertCount(1, $message->attachments);
        $pdf = $message->attachments[0];
        self::assertSame(MailAttachment::documentFileName($send->documentNumber()), $pdf->name);
        self::assertStringStartsWith('%PDF-', $pdf->bytes);
        self::assertGreaterThan(1000, \strlen($pdf->bytes));
        self::assertSame($send->pdfSha256(), hash('sha256', $pdf->bytes));
        self::assertStringContainsString($pdf->name, $message->text);
        self::assertStringNotContainsString('{link}', $message->text);
    }
}
