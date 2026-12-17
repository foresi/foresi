<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Acme\Fleet\Tests;

use Acme\Fleet\Domain\Vehicle;
use Acme\Fleet\Integration\Tags\VehicleTags;
use Foresi\Audit\Domain\AuditEntry;
use Foresi\Identity\Domain\Role;
use Foresi\Identity\Domain\User;
use Foresi\Identity\Infrastructure\Security\SecurityUser;
use Foresi\Tags\Application\Api\CreateTagInput;
use Foresi\Tags\Application\TagWrites;
use Foresi\Tags\Contract\Tags;
use Foresi\Tags\Domain\TagLink;
use Foresi\Tests\Identity\Support\SignedInBrowser;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * The vehicles carry the firm's tags through the Tags contract (module API
 * 3.18), each change in the vehicle's history, counted in Settings → Tags.
 */
final class FleetTagsTest extends WebTestCase
{
    private const string VAN = '0193a000-0000-7000-8000-0000000000aa';

    private KernelBrowser $client;
    private SignedInBrowser $browser;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->browser = new SignedInBrowser($this->client, self::getContainer()->get('doctrine.orm.entity_manager'));
    }

    public function testAVehicleIsTaggedAndItsHistorySaysSo(): void
    {
        $this->actAs($this->browser->seed(role: Role::Member));
        $em = $this->browser->em();
        $em->persist(new Vehicle(self::VAN, 'Delivery van', '1AB 2345', null, new \DateTimeImmutable()));
        $em->flush();
        $writes = self::getContainer()->get(TagWrites::class);
        $leased = $writes->create(new CreateTagInput('Leased'));
        $electric = $writes->create(new CreateTagInput('Electric', 'teal'));

        $this->tags()->set(VehicleTags::KIND, self::VAN, [$leased->id(), $electric->id()]);

        $names = array_map(static fn ($tag): string => $tag->name, $this->tags()->of(VehicleTags::KIND, [self::VAN])[self::VAN]);
        sort($names);
        self::assertSame(['Electric', 'Leased'], $names);
        $history = $em->getRepository(AuditEntry::class)->findBy(['entityClass' => TagLink::class]);
        self::assertCount(2, $history);
        self::assertSame([Vehicle::class, self::VAN], [$history[0]->rootClass(), $history[0]->rootId()]);

        $this->browser->signIn();
        $crawler = $this->client->request('GET', '/settings/tags');
        self::assertResponseIsSuccessful();
        self::assertSame('Vehicles 1', trim($crawler->filter('tr[data-id="'.$leased->id().'"] td')->eq(2)->text()));
    }

    public function testOnlyAVehicleOfTheFleetIsTaggedAndOnlyByTheStaff(): void
    {
        $guest = $this->browser->seed(role: Role::Guest);
        $em = $this->browser->em();
        $em->persist(new Vehicle(self::VAN, 'Delivery van', '1AB 2345', null, new \DateTimeImmutable()));
        $em->flush();
        $targets = self::getContainer()->get(VehicleTags::class);

        $this->actAs($guest);
        self::assertFalse($targets->canTag(VehicleTags::KIND, self::VAN));
        self::assertFalse($targets->canTag(VehicleTags::KIND, '0193a000-0000-7000-8000-0000000000bb'));
        self::assertSame('Delivery van', $targets->label(VehicleTags::KIND, self::VAN));
        self::assertSame('/acme-fleet/vehicles', $targets->url(VehicleTags::KIND, self::VAN));
    }

    private function tags(): Tags
    {
        return self::getContainer()->get(Tags::class);
    }

    private function actAs(User $user): void
    {
        self::getContainer()->get(TokenStorageInterface::class)->setToken(new UsernamePasswordToken(new SecurityUser($user->id(), $user->email(), 'hash'), 'main', ['ROLE_USER']));
    }
}
