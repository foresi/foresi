<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Privacy\Infrastructure;

use Foresi\Privacy\Application\Api\StartExportInput;
use Foresi\Privacy\Application\Export\ExportGeneration;
use Foresi\Privacy\Application\Export\GenerateExport;
use Foresi\Privacy\Application\Export\Readme;
use Foresi\Privacy\Application\Export\RecordHistories;
use Foresi\Privacy\Application\PrivacyRequests;
use Foresi\Privacy\Application\Sources;
use Foresi\Privacy\Application\Subjects;
use Foresi\Privacy\Domain\ErasedRecord;
use Foresi\Privacy\Domain\ExportState;
use Foresi\Privacy\Domain\HistoryErasure;
use Foresi\Privacy\Domain\PrivacyRequest;
use Foresi\Privacy\Domain\RequestState;
use Foresi\Privacy\Infrastructure\Messenger\GenerateExportHandler;
use Foresi\Shared\Contract\UnitOfWork;
use Foresi\Shared\Infrastructure\Module\InstalledModules;
use Foresi\Tests\Privacy\Support\PrivacyTestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * The worker generates the export the owner asked for; whatever fails, the
 * export never stays generating.
 */
final class GenerateExportHandlerTest extends PrivacyTestCase
{
    public function testTheMessageGoesToTheQueueAndTheWorkerGeneratesTheExport(): void
    {
        $request = $this->request();
        $this->writes()->startExport(new StartExportInput($request->id()));
        $transport = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $transport);
        $sent = [...$transport->getSent()];
        self::assertCount(1, $sent);
        $message = $sent[0]->getMessage();
        self::assertInstanceOf(GenerateExport::class, $message);

        $this->handler()($message);
        $this->em->clear();

        self::assertSame(ExportState::Ready, $this->em->find(PrivacyRequest::class, $request->id())?->exportState());
    }

    public function testAFailureThatClosedTheEntityManagerMarksTheExportFailed(): void
    {
        $request = $this->request();
        $this->writes()->startExport(new StartExportInput($request->id()));
        $this->em->close();

        $this->handler()(new GenerateExport($request->id(), 'en'));

        $em = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertTrue($em->isOpen(), 'The manager was reset.');
        $em->clear();
        self::assertSame(ExportState::Failed, $em->find(PrivacyRequest::class, $request->id())?->exportState());
    }

    public function testAFailureOutsideTheGenerationMarksTheExportFailedAfterAll(): void
    {
        $request = $this->request();
        $this->writes()->startExport(new StartExportInput($request->id()));
        $container = self::getContainer();
        $unreadable = new class implements PrivacyRequests {
            public function add(PrivacyRequest $request): void
            {
            }

            public function get(string $id): ?PrivacyRequest
            {
                throw new \RuntimeException('The database is gone.');
            }

            public function list(?RequestState $state = null): array
            {
                return [];
            }

            public function ofUser(string $userId): array
            {
                return [];
            }

            public function exportsExpiredBy(\DateTimeImmutable $now): array
            {
                return [];
            }

            public function addErased(ErasedRecord $record): void
            {
            }

            public function erasedOf(string $requestId): array
            {
                return [];
            }

            public function retentionEnded(\DateTimeImmutable $today): array
            {
                return [];
            }

            public function addRun(\Foresi\Privacy\Domain\ErasureRun $run): void
            {
            }

            public function knownRuns(array $ids): array
            {
                return [];
            }

            public function lastRun(string $requestId): ?\Foresi\Privacy\Domain\ErasureRun
            {
                return null;
            }

            public function addHistoryErasure(HistoryErasure $erasure): void
            {
            }

            public function historyErasures(string $requestId): int
            {
                return 0;
            }
        };
        $generation = new ExportGeneration($unreadable, $container->get(Subjects::class), $container->get(Sources::class), $container->get(RecordHistories::class), $this->store(), $container->get(Readme::class), $container->get(InstalledModules::class), $container->get(UnitOfWork::class), $this->clock, new NullLogger());

        new GenerateExportHandler($generation, $container->get('doctrine'))(new GenerateExport($request->id(), 'en'));
        $this->em->clear();

        self::assertSame(ExportState::Failed, $this->em->find(PrivacyRequest::class, $request->id())?->exportState());
    }

    private function handler(): GenerateExportHandler
    {
        return self::getContainer()->get(GenerateExportHandler::class);
    }
}
