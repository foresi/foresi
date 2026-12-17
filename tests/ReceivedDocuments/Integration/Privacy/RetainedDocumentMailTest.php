<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\ReceivedDocuments\Integration\Privacy;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Foresi\ReceivedDocuments\Domain\DocumentSource;
use Foresi\ReceivedDocuments\Domain\ReceivedDocument;
use Foresi\ReceivedDocuments\Domain\ReceivedDocumentContent;
use Foresi\ReceivedDocuments\Integration\Privacy\RetainedDocumentMail;
use Foresi\Shared\Domain\Id;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The mail a received document came with is the source of an accounting
 * record: an erasure keeps every message a received document names.
 */
final class RetainedDocumentMailTest extends KernelTestCase
{
    public function testItRetainsTheMessagesAReceivedDocumentCameWith(): void
    {
        self::bootKernel();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $tool = new SchemaTool($em);
        $metadata = $em->getMetadataFactory()->getAllMetadata();
        $tool->dropSchema($metadata);
        $tool->createSchema($metadata);
        $now = new \DateTimeImmutable('2026-12-10 09:00:00');
        $mail = Id::generate();
        for ($i = 0; $i < 2; ++$i) {
            $em->persist(new ReceivedDocument(ReceivedDocumentContent::blank($now), Id::generate(), $now, DocumentSource::Mail, $mail));
        }
        $another = Id::generate();
        $em->persist(new ReceivedDocument(ReceivedDocumentContent::blank($now), Id::generate(), $now, DocumentSource::Mail, $another));
        $em->persist(new ReceivedDocument(ReceivedDocumentContent::blank($now), Id::generate(), $now));
        $em->flush();

        self::assertSame([$mail], new RetainedDocumentMail($em->getConnection())->retained([$mail, Id::generate()]));
        self::assertEqualsCanonicalizing([$mail, $another], new RetainedDocumentMail($em->getConnection())->retained([$another, Id::generate(), $mail]));
        self::assertSame([], new RetainedDocumentMail($em->getConnection())->retained([]));
    }
}
