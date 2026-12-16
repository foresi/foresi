<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Privacy\Contract;

/**
 * The values of a record for a person's export (ADR 0058), so that a module's
 * PersonalDataSource writes its entities the same way every other module does.
 *
 * Every mapped field of the entity, by its name in snake_case: the columns of
 * an embedded value nested under the name of the property that embeds it, a
 * reference to another record as its id under "<name>_id", dates as ISO 8601,
 * enums as their value. A field the audit log leaves out (a secret, a hash, a
 * counter) is left out here too, unless it declares itself PersonalData.
 */
interface RecordValues
{
    /**
     * @return array<string, mixed>
     */
    public function of(object $entity): array;
}
