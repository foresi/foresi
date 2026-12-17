<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Shared\Contract\Privacy;

/**
 * Declares a mapped property of an entity, or of an embeddable, as holding no
 * personal data (ADR 0058), such as a code, a state, a key or a setting of the
 * firm. On an embedded property it declares every column of the embeddable
 * that does not declare itself.
 *
 * On a custom field (CustomField) it overrides the default of its kind
 * (FieldKind::personalData()).
 *
 * @since module API 3.21
 */
#[\Attribute(\Attribute::TARGET_PROPERTY)]
final readonly class NotPersonalData
{
}
