<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Tags\Support;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Foresi\Identity\Domain\Membership;
use Foresi\Identity\Domain\Role;
use Foresi\Identity\Domain\User;
use Foresi\Identity\Infrastructure\Security\SecurityUser;
use Foresi\Party\Domain\Party;
use Foresi\Party\Domain\PartyKind;
use Foresi\Tags\Application\Api\CreateTagInput;
use Foresi\Tags\Application\TagReads;
use Foresi\Tags\Application\TagWrites;
use Foresi\Tags\Contract\Tags;
use Foresi\Tags\Contract\TagView;
use Foresi\Tags\Domain\Tag;
use Foresi\Tests\Tags\Fixtures\FixtureTagTarget;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * A firm with an owner, a member and a guest on Sunday 13 December 2026 at
 * 10:00 UTC, the owner signed in, and the notes of FixtureTagTarget to tag.
 */
abstract class TagsTestCase extends KernelTestCase
{
    protected EntityManagerInterface $em;
    protected Membership $owner;
    protected Membership $member;
    protected Membership $guest;
    protected MockClock $clock;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get('doctrine.orm.entity_manager');
        $tool = new SchemaTool($this->em);
        $metadata = $this->em->getMetadataFactory()->getAllMetadata();
        $tool->dropSchema($metadata);
        $tool->createSchema($metadata);
        $this->clock = new MockClock('2026-12-13 10:00:00', 'UTC');
        Clock::set($this->clock);
        $this->owner = $this->person('owner@example.com', 'Olivia Owner', Role::Owner);
        $this->member = $this->person('member@example.com', 'Morgan Member', Role::Member);
        $this->guest = $this->person('guest@example.com', 'Alex Guest', Role::Guest);
        $this->em->flush();
        $this->signIn($this->owner);
    }

    protected function tearDown(): void
    {
        Clock::set(new NativeClock());
        parent::tearDown();
    }

    protected function signIn(Membership $membership): void
    {
        $user = $membership->user();
        self::getContainer()->get(TokenStorageInterface::class)->setToken(new UsernamePasswordToken(new SecurityUser($user->id(), $user->email(), 'hash'), 'main', ['ROLE_USER']));
    }

    protected function writes(): TagWrites
    {
        return self::getContainer()->get(TagWrites::class);
    }

    protected function reads(): TagReads
    {
        return self::getContainer()->get(TagReads::class);
    }

    protected function tags(): Tags
    {
        return self::getContainer()->get(Tags::class);
    }

    protected function notes(): FixtureTagTarget
    {
        $notes = self::getContainer()->get(FixtureTagTarget::class); // @phpstan-ignore symfonyContainer.serviceNotFound (registered in the test environment only, and PHPStan reads the dev container)
        self::assertInstanceOf(FixtureTagTarget::class, $notes);

        return $notes;
    }

    protected function tag(string $name, ?string $colour = null): Tag
    {
        return $this->writes()->create(new CreateTagInput($name, $colour));
    }

    /**
     * Tags a note of the fixture.
     *
     * @param list<Tag> $tags
     */
    protected function tagNote(string $noteId, array $tags): void
    {
        $this->tags()->set(FixtureTagTarget::KIND, $noteId, array_map(static fn (Tag $tag): string => $tag->id(), $tags));
    }

    /**
     * @return list<string> the names of a note's tags, as Contract\Tags gives them
     */
    protected function namesOn(string $noteId): array
    {
        return array_map(static fn (TagView $tag): string => $tag->name, $this->tags()->of(FixtureTagTarget::KIND, [$noteId])[$noteId] ?? []);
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
