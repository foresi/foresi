<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Shared\Infrastructure\Markdown;

use Foresi\Shared\Application\RecordReferenceSyntax;
use League\CommonMark\Parser\Inline\InlineParserInterface;
use League\CommonMark\Parser\Inline\InlineParserMatch;
use League\CommonMark\Parser\InlineParserContext;

/**
 * Reads "[text](kind:UUID)" as a reference to a record, before the link parser
 * could take it for a link of a scheme the sanitiser drops.
 */
final class RecordReferenceParser implements InlineParserInterface
{
    public function getMatchDefinition(): InlineParserMatch
    {
        return InlineParserMatch::regex(RecordReferenceSyntax::PATTERN);
    }

    public function parse(InlineParserContext $inlineContext): bool
    {
        [$text, $kind, $id] = $inlineContext->getSubMatches();
        $inlineContext->getCursor()->advanceBy($inlineContext->getFullMatchLength());
        $inlineContext->getContainer()->appendChild(new RecordReference(RecordReferenceSyntax::text($text), $kind, strtolower($id)));

        return true;
    }
}
