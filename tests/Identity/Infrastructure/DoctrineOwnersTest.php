<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Identity\Infrastructure;

use Foresi\Identity\Domain\Role;
use Foresi\Identity\Infrastructure\Doctrine\DoctrineOwners;
use Foresi\Tests\Identity\Support\IdentityFixtures;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The owners a module may mail: active memberships with the owner role.
 */
final class DoctrineOwnersTest extends KernelTestCase
{
    public function testTheOwnersWithTheirLanguageAndNoOneElse(): void
    {
        self::bootKernel();
        $em = self::getContainer()->get('doctrine.orm.entity_manager');
        $fixtures = new IdentityFixtures($em);
        $fixtures->rebuildSchema();
        $owner = $fixtures->user('owner@example.com');
        $owner->changeLocale('cs');
        $fixtures->join($owner);
        $fixtures->join($fixtures->user('member@example.com'), Role::Member);
        $gone = $fixtures->user('gone@example.com');
        $fixtures->join($gone);
        $em->getConnection()->executeStatement('UPDATE membership SET disabled_at = ? WHERE user_id = ?', ['2026-12-01 10:00:00', $gone->id()]);
        $em->flush();

        self::assertSame([['email' => 'owner@example.com', 'locale' => 'cs']], new DoctrineOwners($em)->list());
    }
}
