<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Shared\Application\Language;

/**
 * Marks the field of an operation's input that is the code of a language: one of
 * those this instance offers, which become its enum in the API, in the MCP tool
 * and in the check of what is sent.
 */
#[\Attribute(\Attribute::TARGET_PARAMETER)]
final readonly class LanguageCode
{
}
