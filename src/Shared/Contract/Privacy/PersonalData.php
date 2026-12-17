<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Shared\Contract\Privacy;

/**
 * Declares a mapped property of an entity, or of an embeddable, as personal
 * data of a natural person (ADR 0058). On an embedded property it declares
 * every column of the embeddable that does not declare itself.
 *
 * The declaration drives what Foresi does for a person's request by default:
 * the export takes the value, the erasure replaces it as its kind says, and
 * the history redacts it. A module writes code only for how its records link
 * to a person, for files and for what the law makes it keep
 * (PersonalDataSource).
 *
 * Every text or JSON column of an entity declares itself with this attribute
 * or with NotPersonalData; a test of Foresi fails on a new one that does not.
 *
 * @since module API 3.21
 */
#[\Attribute(\Attribute::TARGET_PROPERTY)]
final readonly class PersonalData
{
    /** What an erased value reads, in a record and in its history. */
    public const string ERASED = '[erased]';

    public function __construct(
        public PersonalDataKind $kind = PersonalDataKind::Identifying,
    ) {
    }
}
