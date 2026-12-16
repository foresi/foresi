<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Mail\Contract;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Tells Mail which stored messages a record the law requires to keep holds,
 * such as the mail a bank statement or a received invoice came in. A consumer
 * of messages implements it (tagged foresi.mail.retained_messages); the
 * erasure of a person's data keeps such a message unchanged, and erases or
 * removes every other one.
 */
#[AutoconfigureTag(self::TAG)]
interface RetainedMessages
{
    public const string TAG = 'foresi.mail.retained_messages';

    /**
     * Of these messages, the ones a record of the module that must be kept
     * holds.
     *
     * @param list<string> $messageIds
     *
     * @return list<string>
     */
    public function retained(array $messageIds): array;
}
