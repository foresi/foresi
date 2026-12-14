<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Shared\Contract\Privacy;

/**
 * Why a record belongs to a data subject's request (ADR 0058).
 *
 * @since module API 3.21
 */
enum FoundBy: string
{
    /** It links one of the subject's contacts. */
    case Contact = 'contact';

    /** It links one of the subject's users, such as its author or assignee. */
    case User = 'user';

    /** It holds one of the subject's e-mail addresses. */
    case EmailAddress = 'email_address';

    /** Its free text mentions the subject's name or e-mail address. */
    case Mention = 'mention';
}
