<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Party\Infrastructure;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Foresi\Party\Application\FirmRefused;
use Foresi\Party\Application\FirmWrites;
use Foresi\Party\Application\LegalEntityInput;
use Foresi\Party\Domain\Address;
use Foresi\Party\Domain\LegalEntity;
use Foresi\Party\Domain\RegistrationNumber;
use Foresi\Party\Domain\VatId;
use Foresi\Party\Domain\VatStatus;
use Foresi\Shared\Application\ActorRole;
use Foresi\Tests\Party\Infrastructure\Support\SwitchableRole;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The firm settings page sets up and changes the firm through FirmWrites, as
 * the API does: the owner only, and a VAT ID kept while the status needs one.
 */
final class FirmWritesTest extends KernelTestCase
{
    private SwitchableRole $role;

    public function testOnlyTheOwnerSetsUpTheFirm(): void
    {
        $writes = $this->writes(owner: false);

        try {
            $writes->setUp($this->input(VatStatus::Registered, 'CZ27082440'));
            self::fail('A member set up the firm.');
        } catch (FirmRefused $refused) {
            self::assertSame('owner_only', $refused->reason());
        }
        self::assertSame([], $this->em()->getRepository(LegalEntity::class)->findAll());
    }

    public function testOnlyTheOwnerChangesTheFirm(): void
    {
        $writes = $this->writes(owner: true);
        $writes->setUp($this->input(VatStatus::Registered, 'CZ27082440'));
        $this->role->owner = false;

        $this->expectExceptionObject(FirmRefused::ownerOnly());
        $writes->change($this->input(VatStatus::Registered, 'CZ27082440', 'Changed s.r.o.'), null, null);
    }

    public function testTheSetUpKeepsTheLogoAndTheStamp(): void
    {
        $firm = $this->writes(owner: true)->setUp($this->input(VatStatus::Registered, 'CZ27082440'), 'logo.png', 'stamp.png');

        self::assertSame(['logo.png', 'stamp.png'], [$firm->logo(), $firm->stamp()]);
    }

    public function testAPayerKeepsItsVatId(): void
    {
        $writes = $this->writes(owner: true);
        $writes->setUp($this->input(VatStatus::Registered, 'CZ27082440'));

        try {
            $writes->change($this->input(VatStatus::Registered, null, 'Changed s.r.o.'), null, null);
            self::fail('The VAT ID of a payer was removed.');
        } catch (FirmRefused $refused) {
            self::assertSame('vat_id_missing', $refused->reason());
        }

        self::assertSame('Changed s.r.o.', $writes->change($this->input(VatStatus::Registered, 'CZ27082440', 'Changed s.r.o.'), null, 'stamp.png')->name());
    }

    public function testAFirmThatIsNoPayerMayHaveAVatIdOrNone(): void
    {
        $writes = $this->writes(owner: true);
        $writes->setUp($this->input(VatStatus::NotRegistered, null));

        self::assertSame('CZ27082440', $writes->change($this->input(VatStatus::NotRegistered, 'CZ27082440'), null, null)->vatId()?->toString());
        self::assertNull($writes->change($this->input(VatStatus::NotRegistered, null), null, null)->vatId());
    }

    private function writes(bool $owner): FirmWrites
    {
        self::bootKernel();
        $metadata = $this->em()->getMetadataFactory()->getAllMetadata();
        $tool = new SchemaTool($this->em());
        $tool->dropSchema($metadata);
        $tool->createSchema($metadata);
        $container = self::getContainer();
        $this->role = new SwitchableRole($owner);
        $container->set(ActorRole::class, $this->role);
        $writes = $container->get('test.firm_writes'); // @phpstan-ignore symfonyContainer.serviceNotFound (registered in the test environment only, and PHPStan reads the dev container)
        self::assertInstanceOf(FirmWrites::class, $writes);

        return $writes;
    }

    private function input(VatStatus $status, ?string $vatId, string $name = 'Example s.r.o.'): LegalEntityInput
    {
        return new LegalEntityInput($name, new RegistrationNumber('CZ', '27082440'), null === $vatId ? null : VatId::fromString($vatId), new Address('Example Street 1', 'Example City', '110 00', 'CZ'), $status, 'Example register, entry C 1');
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get('doctrine.orm.entity_manager');
    }
}
