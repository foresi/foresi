<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Privacy\Support;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Foresi\Identity\Domain\Membership;
use Foresi\Identity\Domain\Role;
use Foresi\Identity\Domain\User;
use Foresi\Identity\Infrastructure\Security\SecurityUser;
use Foresi\Party\Domain\EmailPurpose;
use Foresi\Party\Domain\Party;
use Foresi\Party\Domain\PartyEmail;
use Foresi\Party\Domain\PartyKind;
use Foresi\Privacy\Application\Api\RecordRequestInput;
use Foresi\Privacy\Application\Export\ExportStore;
use Foresi\Privacy\Application\RequestReads;
use Foresi\Privacy\Application\RequestWrites;
use Foresi\Privacy\Domain\PrivacyRequest;
use Foresi\Tests\Privacy\Fixtures\FixtureAddress;
use Foresi\Tests\Privacy\Fixtures\FixtureLetter;
use Foresi\Tests\Privacy\Fixtures\FixtureLetterSource;
use Foresi\Tests\Privacy\Fixtures\FixtureSender;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * A firm with an owner, a member and a guest on Tuesday 15 December 2026 at
 * 10:00 UTC, the owner signed in, and Jana Example, a person among the contacts
 * with an e-mail address, whom the letters of FixtureLetterSource are about.
 */
abstract class PrivacyTestCase extends KernelTestCase
{
    protected EntityManagerInterface $em;
    protected Membership $owner;
    protected Membership $member;
    protected Membership $guest;
    protected Party $jana;
    protected MockClock $clock;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get('doctrine.orm.entity_manager');
        $tool = new SchemaTool($this->em);
        $metadata = $this->em->getMetadataFactory()->getAllMetadata();
        $tool->dropSchema($metadata);
        $tool->createSchema($metadata);
        $this->clock = new MockClock('2026-12-15 10:00:00', 'UTC');
        Clock::set($this->clock);
        $this->owner = $this->person('owner@example.com', 'Olivia Owner', Role::Owner);
        $this->member = $this->person('member@example.com', 'Morgan Member', Role::Member);
        $this->guest = $this->person('guest@example.com', 'Alex Guest', Role::Guest);
        $this->jana = new Party(PartyKind::Person, 'Jana Example', null, null, '+420 600 000 000');
        $this->em->persist($this->jana);
        $this->em->persist(new PartyEmail($this->jana, 'jana@example.com', EmailPurpose::General));
        $this->em->flush();
        $this->signIn($this->owner);
        new Filesystem()->remove($this->exportsDir());
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->exportsDir());
        Clock::set(new NativeClock());
        parent::tearDown();
    }

    protected function signIn(Membership $membership): void
    {
        $user = $membership->user();
        self::getContainer()->get(TokenStorageInterface::class)->setToken(new UsernamePasswordToken(new SecurityUser($user->id(), $user->email(), 'hash'), 'main', ['ROLE_USER']));
    }

    protected function writes(): RequestWrites
    {
        return self::getContainer()->get(RequestWrites::class);
    }

    protected function reads(): RequestReads
    {
        return self::getContainer()->get(RequestReads::class);
    }

    protected function store(): ExportStore
    {
        return self::getContainer()->get(ExportStore::class);
    }

    protected function letters(): FixtureLetterSource
    {
        $letters = self::getContainer()->get(FixtureLetterSource::class); // @phpstan-ignore symfonyContainer.serviceNotFound (registered in the test environment only, and PHPStan reads the dev container)
        self::assertInstanceOf(FixtureLetterSource::class, $letters);

        return $letters;
    }

    protected function exportsDir(): string
    {
        $dir = self::getContainer()->getParameter('app.privacy_exports_dir');
        self::assertIsString($dir);

        return $dir;
    }

    protected function request(string $kind = 'access', bool $contact = true, ?string $userId = null, ?string $receivedOn = null): PrivacyRequest
    {
        return $this->writes()->record(new RecordRequestInput($kind, $contact ? $this->jana->id() : null, $userId, $receivedOn));
    }

    protected function letter(string $body, ?string $partyId = null, ?string $userId = null, ?string $copyPath = null): FixtureLetter
    {
        $letter = new FixtureLetter($partyId, $userId, $body, new FixtureSender('Jana Example', new FixtureAddress('1 Example Street', 'CZ')), new \DateTimeImmutable('2026-12-01'));
        $letter->copyPath = $copyPath;
        $letter->secretHash = 'not-exported';
        $this->em->persist($letter);
        $this->em->flush();

        return $letter;
    }

    private function person(string $email, string $name, Role $role): Membership
    {
        $user = new User($email, 'hash', $name);
        $contact = null;
        if (Role::Guest === $role) {
            $contact = new Party(PartyKind::Person, $name, null, null, '');
            $this->em->persist($contact);
        }
        $membership = new Membership($user, $role, $contact);
        $this->em->persist($user);
        $this->em->persist($membership);

        return $membership;
    }
}
