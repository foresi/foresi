<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Shared\Infrastructure\Markdown;

use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;
use Symfony\Component\HtmlSanitizer\Visitor\AttributeSanitizer\AttributeSanitizerInterface;

/**
 * The record a reference's placeholder names: its kind and a UUID, nothing else.
 */
final class RecordReferenceId implements AttributeSanitizerInterface
{
    public function getSupportedElements(): array
    {
        return ['span'];
    }

    public function getSupportedAttributes(): array
    {
        return [RecordReferenceRenderer::ATTRIBUTE];
    }

    public function sanitizeAttribute(string $element, string $attribute, string $value, HtmlSanitizerConfig $config): ?string
    {
        return 1 === preg_match('/\A[a-z][a-z0-9_]{0,39}:[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/', $value) ? $value : null;
    }
}
