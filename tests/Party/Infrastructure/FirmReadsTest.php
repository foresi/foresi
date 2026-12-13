<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Party\Infrastructure;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Foresi\Party\Application\LegalEntities;
use Foresi\Party\Domain\Address;
use Foresi\Party\Domain\LegalEntity;
use Foresi\Party\Domain\RegistrationNumber;
use Foresi\Party\Domain\VatStatus;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The firms are read once a request (FirmReads): a page asks for the firm many times. A firm
 * saved, a cleared entity manager and the next request read them again.
 */
final class FirmReadsTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private LegalEntities $firms;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get('doctrine.orm.entity_manager');
        $tool = new SchemaTool($this->em);
        $metadata = $this->em->getMetadataFactory()->getAllMetadata();
        $tool->dropSchema($metadata);
        $tool->createSchema($metadata);
        $this->firms = self::getContainer()->get(LegalEntities::class);
        $this->em->persist($this->firm('Example Firm s.r.o.'));
        $this->em->flush();
    }

    public function testTheFirmsAreReadOnceARequest(): void
    {
        $queries = self::getContainer()->get('doctrine.debug_data_holder');
        $queries->reset();
        for ($i = 0; $i < 5; ++$i) {
            self::assertCount(1, $this->firms->all());
        }

        self::assertCount(1, $queries->getData()['default'] ?? []);
    }

    public function testAFirmSavedInTheSameRequestIsSeenAtOnce(): void
    {
        $firm = $this->firms->all()[0];
        $firm->update('Another Firm s.r.o.', new RegistrationNumber('CZ', '12345695'), null, $firm->address(), VatStatus::Registered, '');
        $this->em->flush();
        $this->em->persist($this->firm('A Firm Before s.r.o.'));
        $this->em->flush();

        self::assertSame(['A Firm Before s.r.o.', 'Another Firm s.r.o.'], array_map(static fn (LegalEntity $firm): string => $firm->name(), $this->firms->all()));
    }

    public function testAClearedEntityManagerReadsTheFirmsAgainManaged(): void
    {
        $this->firms->all();
        $this->em->clear();

        self::assertTrue($this->em->contains($this->firms->all()[0]));
    }

    public function testASecondRequestDoesNotSeeTheFirmsOfTheFirst(): void
    {
        self::assertSame('Example Firm s.r.o.', $this->firms->all()[0]->name());

        // Behind the cache's back, as another process would.
        $this->em->getConnection()->executeStatement("UPDATE legal_entity SET name = 'Renamed Firm s.r.o.'");
        $this->em->clear();
        self::assertSame('Renamed Firm s.r.o.', $this->firms->all()[0]->name());
        $this->em->getConnection()->executeStatement("UPDATE legal_entity SET name = 'Elsewhere Firm s.r.o.'");
        self::assertSame('Renamed Firm s.r.o.', $this->firms->all()[0]->name());

        // What the kernel does between two requests of a worker.
        self::getContainer()->get('services_resetter')->reset();
        $this->em->clear();

        self::assertSame('Elsewhere Firm s.r.o.', $this->firms->all()[0]->name());
    }

    private function firm(string $name): LegalEntity
    {
        return new LegalEntity($name, new RegistrationNumber('CZ', '12345695'), null, new Address('Example Street 1', 'Example City', '100 00', 'CZ'), VatStatus::Registered, '');
    }
}
