<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Banking\Integration\Privacy;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Foresi\Banking\Domain\InboundMessage;
use Foresi\Banking\Integration\Privacy\RetainedBankMail;
use Foresi\Shared\Domain\Id;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The mail of a bank feed is the source of accounting records: an erasure
 * keeps every message an inbound message names.
 */
final class RetainedBankMailTest extends KernelTestCase
{
    public function testItRetainsTheMessagesOfTheBankFeedOnly(): void
    {
        self::bootKernel();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $tool = new SchemaTool($em);
        $metadata = $em->getMetadataFactory()->getAllMetadata();
        $tool->dropSchema($metadata);
        $tool->createSchema($metadata);
        $statement = Id::generate();
        $notice = Id::generate();
        $em->persist(new InboundMessage(Id::generate(), Id::generate(), $statement));
        $em->persist(new InboundMessage(Id::generate(), Id::generate(), $notice));
        $em->flush();
        $other = Id::generate();

        self::assertEqualsCanonicalizing([$statement, $notice], new RetainedBankMail($em->getConnection())->retained([$statement, $other, $notice]));
        self::assertSame([], new RetainedBankMail($em->getConnection())->retained([]));
    }
}
