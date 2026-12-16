<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\ReceivedDocuments\Integration\Privacy;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Foresi\Mail\Contract\RetainedMessages;

/**
 * The mail a received document came with is the source of an accounting
 * record kept as the law requires: every message a received document names,
 * whatever its state, is retained.
 */
final readonly class RetainedDocumentMail implements RetainedMessages
{
    private const int CHUNK = 500;

    public function __construct(private Connection $db)
    {
    }

    public function retained(array $messageIds): array
    {
        $retained = [];
        foreach (array_chunk($messageIds, self::CHUNK) as $chunk) {
            foreach ($this->db->fetchFirstColumn('SELECT DISTINCT source_mail_id FROM received_document WHERE source_mail_id IN (?)', [$chunk], [ArrayParameterType::STRING]) as $id) {
                if (\is_string($id)) {
                    $retained[] = $id;
                }
            }
        }

        return $retained;
    }
}
