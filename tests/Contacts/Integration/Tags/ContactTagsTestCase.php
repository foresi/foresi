<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Contacts\Integration\Tags;

use Doctrine\ORM\EntityManagerInterface;
use Foresi\Contacts\Application\ContactTags;
use Foresi\Contacts\Application\CreateParty;
use Foresi\Events\Infrastructure\Dbal\EventLogTable;
use Foresi\Identity\Domain\Role;
use Foresi\Identity\Domain\User;
use Foresi\Identity\Infrastructure\Security\SecurityUser;
use Foresi\Party\Domain\Address;
use Foresi\Party\Domain\PartyKind;
use Foresi\Party\Domain\PartyRole;
use Foresi\Tags\Application\Api\CreateTagInput;
use Foresi\Tags\Application\TagWrites;
use Foresi\Tests\Identity\Support\SignedInBrowser;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * A member of the firm with the address book and the firm's tags (spec 36.18): contacts,
 * tags and the tags of a contact made as that member, outside any request.
 */
abstract class ContactTagsTestCase extends WebTestCase
{
    protected KernelBrowser $client;
    protected SignedInBrowser $browser;
    protected EntityManagerInterface $em;
    protected User $member;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->em = self::getContainer()->get('doctrine.orm.entity_manager');
        $this->browser = new SignedInBrowser($this->client, $this->em);
        $this->member = $this->browser->seed(role: Role::Member);
    }

    /**
     * Runs the work as the person, the member when none is given, and flushes it.
     *
     * @template T
     *
     * @param \Closure(): T $work
     *
     * @return T
     */
    protected function as(\Closure $work, ?User $user = null): mixed
    {
        $tokens = self::getContainer()->get(TokenStorageInterface::class);
        $before = $tokens->getToken();
        $tokens->setToken(new UsernamePasswordToken(SecurityUser::fromUser($user ?? $this->member), 'main', ['ROLE_USER']));
        try {
            $result = $work();
            $this->em->flush();

            return $result;
        } finally {
            $tokens->setToken($before);
        }
    }

    protected function contact(string $name, PartyKind $kind = PartyKind::Person): string
    {
        return $this->as(fn (): string => self::getContainer()->get(CreateParty::class)->create($kind, $name, null, null, '', '', [PartyRole::Customer], new Address('Example Street 1', 'Example City', '100 00', 'CZ'))->id());
    }

    protected function tag(string $name, string $colour = 'green'): string
    {
        return $this->as(fn (): string => self::getContainer()->get(TagWrites::class)->create(new CreateTagInput($name, $colour))->id());
    }

    /**
     * @param list<string> $tagIds
     */
    protected function tagContact(string $contactId, array $tagIds): void
    {
        $this->as(function () use ($contactId, $tagIds): void {
            $this->tags()->set($contactId, $tagIds);
        });
    }

    protected function tags(): ContactTags
    {
        return self::getContainer()->get(ContactTags::class);
    }

    /**
     * @return list<array<mixed>> the payloads of the contacts.contact.updated of the contact, oldest first
     */
    protected function updated(string $contactId): array
    {
        $rows = $this->em->getConnection()->fetchFirstColumn(
            'SELECT '.EventLogTable::DATA.' FROM '.EventLogTable::LOG.' WHERE '.EventLogTable::NAME.' = ? AND '.EventLogTable::SUBJECT_ID.' = ? ORDER BY '.EventLogTable::ID,
            ['contacts.contact.updated', $contactId],
        );

        return array_map(static function (mixed $row): array {
            self::assertIsString($row);
            $data = json_decode($row, true, flags: \JSON_THROW_ON_ERROR);
            self::assertIsArray($data);

            return $data;
        }, $rows);
    }
}
