<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Privacy\Infrastructure\Messenger;

use Foresi\Privacy\Application\Export\ExportQueue;
use Foresi\Privacy\Application\Export\GenerateExport;
use Symfony\Component\Messenger\MessageBusInterface;

final readonly class MessengerExportQueue implements ExportQueue
{
    public function __construct(private MessageBusInterface $bus)
    {
    }

    public function queue(GenerateExport $message): void
    {
        $this->bus->dispatch($message);
    }
}
