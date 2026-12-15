<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Timesheet\Integration\Ui\Controller;

use Doctrine\ORM\EntityManagerInterface;
use Foresi\Identity\Domain\Role;
use Foresi\Tests\Identity\Support\IdentityFixtures;
use Foresi\Timesheet\Domain\PersonRate;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The owner sets the hourly rate of a person on Identity's people screen, and
 * time tracking keeps it (ADR 0060).
 */
final class PersonRateTest extends WebTestCase
{
    private const string OWNER = 'owner@example.com';
    private const string MEMBER = 'member@example.com';

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private IdentityFixtures $fixtures;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->em = self::getContainer()->get('doctrine.orm.entity_manager');
        $this->fixtures = new IdentityFixtures($this->em);
        $this->fixtures->rebuildSchema();
        $this->fixtures->join($this->fixtures->user(self::OWNER));
    }

    public function testTheOwnerSetsTheHourlyRateOfAPerson(): void
    {
        $this->fixtures->join($this->fixtures->user(self::MEMBER), Role::Member);
        $membership = $this->membershipOf(self::MEMBER);
        $this->signIn(self::OWNER);
        $crawler = $this->client->request('GET', '/settings/people/'.$membership.'/edit');
        self::assertSame('', $crawler->filter('#rate')->attr('value'));

        $crawler = $this->client->submit($crawler->filter('form#person-form')->form(['rate' => '-5']));
        self::assertResponseStatusCodeSame(422);
        self::assertSame('Enter a rate, such as 1500 or 1500.50.', trim($crawler->filter('#rate-error')->text()));

        $this->client->submit($crawler->filter('form#person-form')->form(['rate' => '900', 'rateCurrency' => 'USD']));
        self::assertResponseRedirects('/settings/people');
        $crawler = $this->client->request('GET', '/settings/people/'.$membership.'/edit');
        self::assertSame('900.00', $crawler->filter('#rate')->attr('value'));
        self::assertSame('USD', $crawler->filter('#rate-currency option[selected]')->attr('value'));
        $rate = $this->em->getRepository(PersonRate::class)->findOneBy(['membership' => $membership])?->rate();
        self::assertSame([90000, 'USD'], [$rate?->minor(), $rate?->currency()->code()]);

        // A rate changed is the same row; an empty field takes it away.
        $this->client->submit($crawler->filter('form#person-form')->form(['rate' => '950', 'rateCurrency' => 'USD']));
        self::assertSame(1, $this->em->getRepository(PersonRate::class)->count([]));
        $crawler = $this->client->request('GET', '/settings/people/'.$membership.'/edit');
        $this->client->submit($crawler->filter('form#person-form')->form(['rate' => '']));
        self::assertResponseRedirects('/settings/people');
        $this->em->clear();
        self::assertSame(0, $this->em->getRepository(PersonRate::class)->count([]));

        // The people screen shows no rate, not even to the owner, and a member never reaches the form.
        $this->client->request('GET', '/settings/people');
        self::assertStringNotContainsString('950.00', (string) $this->client->getResponse()->getContent());
        $this->signIn(self::MEMBER);
        $this->client->request('GET', '/settings/people/'.$membership.'/edit');
        self::assertResponseStatusCodeSame(403);
    }

    private function signIn(string $email): void
    {
        $crawler = $this->client->request('GET', '/login');
        $this->client->submit($crawler->filter('form button[type="submit"]')->form(['_username' => $email, '_password' => IdentityFixtures::PASSWORD]));
    }

    private function membershipOf(string $email): string
    {
        $ids = $this->em->getConnection()->fetchFirstColumn('SELECT m.id FROM membership m JOIN app_user u ON u.id = m.user_id WHERE u.email = ?', [$email]);
        self::assertCount(1, $ids);
        self::assertIsString($ids[0]);

        return $ids[0];
    }
}
