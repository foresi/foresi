<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Ui\Contract\Component;

/**
 * The preview of the Markdown editor: a screen that offers a preview URL checks this
 * CSRF token id on it.
 *
 * Since module API 4.0.
 */
final class MarkdownPreview
{
    public const string TOKEN = 'markdown_preview';

    private function __construct()
    {
    }
}
