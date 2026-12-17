<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Invoicing\Application;

use Foresi\Invoicing\Application\AttachedMailBody;
use Foresi\Invoicing\Application\MailAttachment;
use Foresi\Shared\Infrastructure\Markdown\CommonMarkMarkdown;
use PHPUnit\Framework\TestCase;

final class AttachedMailBodyTest extends TestCase
{
    public function testTheLinkBecomesTheNameOfTheAttachment(): void
    {
        $body = new AttachedMailBody("Dear customer,\nthe invoice: {link}\n\nRegards", '2026-0001.pdf (attached)', new CommonMarkMarkdown());

        self::assertSame("Dear customer,\nthe invoice: 2026-0001.pdf (attached)\n\nRegards", $body->text());
        self::assertSame("<p>Dear customer,<br />\nthe invoice: 2026-0001.pdf (attached)</p>\n<p>Regards</p>", $body->html());
    }

    public function testAMarkdownLinkToItKeepsItsTextOnly(): void
    {
        $body = new AttachedMailBody('[Open the *invoice*]({link}) or [ask](mailto:office@example.com)', 'x.pdf', new CommonMarkMarkdown());

        self::assertSame('Open the *invoice* or [ask](mailto:office@example.com)', $body->text());
        self::assertSame('<p>Open the <em>invoice</em> or <a href="mailto:office&#64;example.com" rel="noopener noreferrer nofollow">ask</a></p>', $body->html());
    }

    public function testNothingIsAddedToABodyWithoutTheLink(): void
    {
        $body = new AttachedMailBody("Dear customer \n\n", 'x.pdf', new CommonMarkMarkdown());

        self::assertSame("Dear customer \n\n", $body->text());
        self::assertSame('<p>Dear customer</p>', $body->html());
    }

    public function testTheNameIsTextNotMarkup(): void
    {
        $body = new AttachedMailBody('See {link}', '*bold*_<b>x</b>.pdf', new CommonMarkMarkdown());

        self::assertSame('See *bold*_<b>x</b>.pdf', $body->text());
        self::assertSame('<p>See *bold*_&lt;b&gt;x&lt;/b&gt;.pdf</p>', $body->html());
    }

    public function testTheFileNameOfADocumentKeepsSafeCharacters(): void
    {
        self::assertSame('FV-2026_0001.pdf', MailAttachment::documentFileName('FV/2026_0001'));
        self::assertSame('document.pdf', MailAttachment::documentFileName(' / '));
    }

    public function testAnAttachmentNameCannotBreakALine(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new MailAttachment("a\r\nBcc: x@example.com", 'bytes');
    }
}
