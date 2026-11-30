<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Shared\Infrastructure\Markdown;

use Foresi\Shared\Application\Markdown;
use League\CommonMark\Environment\Environment;
use League\CommonMark\Event\DocumentParsedEvent;
use League\CommonMark\Extension\Autolink\AutolinkExtension;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\CommonMark\Node\Block\Heading;
use League\CommonMark\Extension\Strikethrough\StrikethroughExtension;
use League\CommonMark\Extension\TaskList\TaskListExtension;
use League\CommonMark\MarkdownConverter;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\HtmlSanitizer\HtmlSanitizer;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerInterface;

/**
 * CommonMark with the task lists, strikethrough and autolinks of GitHub Flavored
 * Markdown, plus mentions. Raw HTML in the source is escaped; the output then
 * passes an allow-list sanitizer, so a gap in the parser cannot reach the page.
 * Headings start at h3, so a text never outranks the headings of the page it is on.
 * A mail gets the same, without images: it could not load them.
 */
#[AsAlias(Markdown::class)]
final readonly class CommonMarkMarkdown implements Markdown
{
    /** "#" renders as h3. */
    private const int HEADING_OFFSET = 2;

    private MarkdownConverter $converter;

    private HtmlSanitizerInterface $sanitizer;

    private HtmlSanitizerInterface $mailSanitizer;

    public function __construct()
    {
        $environment = new Environment([
            'html_input' => 'escape',
            'allow_unsafe_links' => false,
            'max_nesting_level' => 20,
            'max_delimiters_per_line' => 1000,
            // A line break in the source is a line break on the page, as in GitHub comments.
            'renderer' => ['soft_break' => "<br>\n"],
        ]);
        $environment->addExtension(new CommonMarkCoreExtension());
        $environment->addExtension(new AutolinkExtension());
        $environment->addExtension(new StrikethroughExtension());
        $environment->addExtension(new TaskListExtension());
        $environment->addInlineParser(new MentionParser(), 100);
        $environment->addRenderer(Mention::class, new MentionRenderer());
        // Before the bracket of a link (20): "[text](kind:UUID)" is no link.
        $environment->addInlineParser(new RecordReferenceParser(), 200);
        $environment->addRenderer(RecordReference::class, new RecordReferenceRenderer());
        $environment->addEventListener(DocumentParsedEvent::class, static function (DocumentParsedEvent $event): void {
            foreach ($event->getDocument()->iterator() as $node) {
                if ($node instanceof Heading) {
                    $node->setLevel(min(6, $node->getLevel() + self::HEADING_OFFSET));
                }
            }
        });
        $this->converter = new MarkdownConverter($environment);
        $this->sanitizer = new HtmlSanitizer($this->sanitizerConfig(true));
        $this->mailSanitizer = new HtmlSanitizer($this->sanitizerConfig(false));
    }

    public function toHtml(string $source): string
    {
        if ('' === trim($source)) {
            return '';
        }

        return trim($this->sanitizer->sanitize($this->converter->convert($source)->getContent()));
    }

    public function toMailHtml(string $source): string
    {
        if ('' === trim($source)) {
            return '';
        }

        return trim($this->mailSanitizer->sanitize($this->converter->convert($source)->getContent()));
    }

    private function sanitizerConfig(bool $images): HtmlSanitizerConfig
    {
        $config = new HtmlSanitizerConfig()
            ->withMaxInputLength(-1)
            ->allowLinkSchemes(['http', 'https', 'mailto'])
            ->allowRelativeLinks(false)
            ->allowMediaSchemes([])
            ->allowRelativeMedias()
            ->withAttributeSanitizer(new OwnAttachmentImages())
            ->withAttributeSanitizer(new MentionClass())
            ->withAttributeSanitizer(new RecordReferenceId())
            ->allowElement('a', ['href'])
            ->forceAttribute('a', 'rel', 'noopener noreferrer nofollow')
            ->allowElement('input', ['type', 'checked', 'disabled'])
            ->forceAttribute('input', 'type', 'checkbox')
            ->forceAttribute('input', 'disabled', 'disabled')
            ->allowElement('span', ['class', RecordReferenceRenderer::ATTRIBUTE]);
        if ($images) {
            $config = $config->allowElement('img', ['src', 'alt']);
        }
        foreach (['p', 'br', 'strong', 'em', 'del', 'ul', 'ol', 'li', 'code', 'pre', 'blockquote', 'h3', 'h4', 'h5', 'h6', 'hr'] as $element) {
            $config = $config->allowElement($element);
        }

        return $config;
    }
}
