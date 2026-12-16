<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Banking\Integration\Privacy;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Foresi\Mail\Contract\RetainedMessages;

/**
 * The mail of a bank feed is the source of the bank movements and statements
 * read from it, accounting records kept as the law requires: every message an
 * inbound message names is retained.
 */
final readonly class RetainedBankMail implements RetainedMessages
{
    private const int CHUNK = 500;

    public function __construct(private Connection $db)
    {
    }

    public function retained(array $messageIds): array
    {
        $retained = [];
        foreach (array_chunk($messageIds, self::CHUNK) as $chunk) {
            foreach ($this->db->fetchFirstColumn('SELECT mail_message_id FROM inbound_message WHERE mail_message_id IN (?)', [$chunk], [ArrayParameterType::STRING]) as $id) {
                if (\is_string($id)) {
                    $retained[] = $id;
                }
            }
        }

        return $retained;
    }
}
