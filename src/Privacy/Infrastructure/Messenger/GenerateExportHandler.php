<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Privacy\Infrastructure\Messenger;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Foresi\Privacy\Application\Export\ExportGeneration;
use Foresi\Privacy\Application\Export\GenerateExport;
use Foresi\Privacy\Domain\ExportState;
use Foresi\Privacy\Domain\PrivacyRequest;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Generates the export of a request in the worker. The generation marks a
 * failure itself; when even that fails, such as on a database error that
 * closed the entity manager, the export is marked failed with a fresh one, so
 * it never stays generating and the queue does not retry it.
 */
#[AsMessageHandler]
final readonly class GenerateExportHandler
{
    public function __construct(private ExportGeneration $generation, private ManagerRegistry $registry)
    {
    }

    public function __invoke(GenerateExport $message): void
    {
        try {
            $this->generation->generate($message);
        } catch (\Throwable) {
            $manager = $this->registry->getManager();
            if ($manager instanceof EntityManagerInterface && !$manager->isOpen()) {
                $manager = $this->registry->resetManager();
            }
            $manager->clear();
            $request = $manager->find(PrivacyRequest::class, $message->requestId);
            if ($request instanceof PrivacyRequest && ExportState::Generating === $request->exportState()) {
                $request->exportFailed();
                $manager->flush();
            }
        }
    }
}
