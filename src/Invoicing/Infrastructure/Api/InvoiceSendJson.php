<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Invoicing\Infrastructure\Api;

use Foresi\Invoicing\Domain\InvoiceSend;
use Foresi\Shared\Infrastructure\Api\JsonValues;

/**
 * One send of a sales document as the API and MCP write it: whom it went to, what
 * it said and where it stands. The mail server's own words on a failure are left
 * out; its code is enough to tell why.
 */
final class InvoiceSendJson
{
    /**
     * @return array<string, mixed>
     */
    public static function send(InvoiceSend $send): array
    {
        return [
            'id' => $send->id(),
            'invoice_id' => $send->invoice()->id(),
            'document_number' => $send->documentNumber(),
            'purpose' => $send->purpose()->value,
            'reminder_step' => $send->reminderStep(),
            'status' => $send->status()->value,
            'to' => $send->to(),
            'cc' => $send->cc(),
            'copy_to' => $send->copyTo(),
            'subject' => $send->subject(),
            'text' => $send->body(),
            'queued_at' => JsonValues::timestamp($send->createdAt()),
            'sent_at' => JsonValues::timestamp($send->sentAt()),
            'failed_at' => JsonValues::timestamp($send->failedAt()),
            'cancelled_at' => JsonValues::timestamp($send->cancelledAt()),
            'attempts' => $send->attempts(),
            'error_code' => $send->lastErrorCode(),
            'first_opened_at' => JsonValues::timestamp($send->firstReadAt()),
            'opened' => $send->readCount(),
        ];
    }
}
