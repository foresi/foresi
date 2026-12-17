<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Shared\Contract\Privacy;

/**
 * What a value of personal data is (ADR 0058), which decides what the export
 * and the erasure of a person do with it by default.
 *
 * @since module API 3.21
 */
enum PersonalDataKind: string
{
    /**
     * The value itself is about the person: a name, an e-mail address, a phone
     * number, an address, a bank account, an identification number. Erasure
     * replaces the whole value.
     */
    case Identifying = 'identifying';

    /**
     * Text written by people that may mention the person, such as a note, a
     * comment or the body of a mail, and JSON copies of other records' values.
     * Erasure replaces the person's names and e-mail addresses in it.
     */
    case FreeText = 'free_text';

    /**
     * The storage key of a file that holds personal data, such as an
     * attachment or a sent PDF. The export includes the file, and erasure
     * deletes it.
     */
    case File = 'file';
}
