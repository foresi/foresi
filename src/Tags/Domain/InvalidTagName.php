<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tags\Domain;

/**
 * A name a tag cannot have: empty or too long.
 */
final class InvalidTagName extends \DomainException
{
}
// Verification of the module subsets on a pull request; never merged.
