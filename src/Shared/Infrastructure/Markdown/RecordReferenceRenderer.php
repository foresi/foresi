<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Shared\Infrastructure\Markdown;

use League\CommonMark\Node\Node;
use League\CommonMark\Renderer\ChildNodeRendererInterface;
use League\CommonMark\Renderer\NodeRendererInterface;
use League\CommonMark\Util\HtmlElement;

/**
 * A reference to a record as a placeholder, <span class="record-ref" data-record="kind:UUID">text</span>:
 * the text alone wherever Markdown shows, and the page that knows the kind
 * (such as the tasks of a meeting's minutes) puts its own after it.
 */
final class RecordReferenceRenderer implements NodeRendererInterface
{
    public const string CLASS_NAME = 'record-ref';
    public const string ATTRIBUTE = 'data-record';

    public function render(Node $node, ChildNodeRendererInterface $childRenderer): HtmlElement
    {
        if (!$node instanceof RecordReference) {
            throw new \InvalidArgumentException(sprintf('Expected a %s, got %s.', RecordReference::class, $node::class));
        }

        return new HtmlElement('span', ['class' => self::CLASS_NAME, self::ATTRIBUTE => $node->kind.':'.$node->id], htmlspecialchars($node->text, \ENT_QUOTES | \ENT_HTML5, 'UTF-8'));
    }
}
