<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Party\Infrastructure\Support;

use Doctrine\ORM\Tools\SchemaTool;
use Foresi\Party\Application\FirmRefused;
use Foresi\Party\Application\FirmWrites;
use Foresi\Party\Application\LegalEntityInput;
use Foresi\Party\Domain\Address;
use Foresi\Party\Domain\RegistrationNumber;
use Foresi\Party\Domain\VatId;
use Foresi\Party\Domain\VatStatus;
use Foresi\Shared\Application\ActorRole;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * What firm-setup-race.php runs: the first-run setup of the firm by its owner,
 * in two processes at the same moment, on an instance without a firm.
 */
abstract class FirmSetUpWorker extends KernelTestCase
{
    public static function seed(): void
    {
        self::bootKernel(['debug' => false]);
        $em = self::getContainer()->get('doctrine.orm.entity_manager');
        $tool = new SchemaTool($em);
        $metadata = $em->getMetadataFactory()->getAllMetadata();
        $tool->dropSchema($metadata);
        $tool->createSchema($metadata);
    }

    /**
     * @return array{result: string, began: float, ended: float}
     */
    public static function perform(string $name, float $startAt): array
    {
        self::bootKernel(['debug' => false]);
        $container = self::getContainer();
        $owner = new readonly class implements ActorRole {
            public function userId(): string
            {
                return '0192f1a4-0000-7000-8000-0000000000a0';
            }

            public function isOwner(): bool
            {
                return true;
            }

            public function isStaff(): bool
            {
                return true;
            }

            public function isStaffMember(string $userId): bool
            {
                return true;
            }
        };
        $container->set(ActorRole::class, $owner);
        $writes = $container->get('test.firm_writes'); // @phpstan-ignore symfonyContainer.serviceNotFound (registered in the test environment only, and PHPStan reads the dev container)
        \PHPUnit\Framework\Assert::assertInstanceOf(FirmWrites::class, $writes);
        $input = new LegalEntityInput($name, new RegistrationNumber('CZ', '12345695'), VatId::fromString('CZ12345695'), new Address('Example Street 1', 'Example City', '100 00', 'CZ'), VatStatus::Registered, 'Example register, entry C 1');

        usleep(max(0, (int) (($startAt - microtime(true)) * 1_000_000)));
        $began = microtime(true);
        try {
            $writes->setUp($input);
            $result = 'created';
        } catch (FirmRefused $refused) {
            $result = $refused->reason();
        }

        return [
            'result' => $result,
            'began' => $began,
            'ended' => microtime(true),
        ];
    }

    /**
     * @return array{firms: list<string>, vat_statuses: int}
     */
    public static function inspect(): array
    {
        self::bootKernel(['debug' => false]);
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');

        /** @var list<string> $firms */
        $firms = $connection->fetchFirstColumn('SELECT name FROM legal_entity');

        $statuses = $connection->fetchOne('SELECT COUNT(*) FROM party_vat_status_period');
        self::assertIsNumeric($statuses);

        return [
            'firms' => $firms,
            'vat_statuses' => (int) $statuses,
        ];
    }
}
