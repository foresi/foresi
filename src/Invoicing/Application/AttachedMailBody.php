<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Invoicing\Application;

use Foresi\Shared\Application\Markdown;

/**
 * The two parts of a mail that carries its document attached instead of a link,
 * on an installation without the page the link would open (ADR 0061). The body is
 * the same Markdown as for a link (LinkedMailBody), so a template written for the
 * link reads well here too: {link} becomes the name of the attachment, such as
 * "2026-0001.pdf (attached)", and a Markdown link to it, such as [Open]({link}),
 * keeps its text. A body without {link} gets nothing added: the attachment is there.
 */
final readonly class AttachedMailBody
{
    private const string LINK = '{'.MailVariables::LINK.'}';
    /** A Markdown link whose target is {link}: [text]({link}). */
    private const string AS_TARGET = '/\[((?:\\\\.|[^\]\\\\])*)\]\(\{'.MailVariables::LINK.'\}\)/';

    private string $source;

    /**
     * @param string $label what stands for {link}, in the language of the mail
     */
    public function __construct(string $body, string $label, private Markdown $markdown)
    {
        $body = (string) preg_replace(self::AS_TARGET, '$1', $body);
        $this->source = str_replace(self::LINK, MailMarkdown::escape($label, false), $body);
    }

    public function text(): string
    {
        return MailMarkdown::plain($this->source);
    }

    public function html(): string
    {
        return $this->markdown->toMailHtml($this->source);
    }
}
