<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Contacts\Infrastructure;

use Foresi\Contacts\Application\CreateParty;
use Foresi\Identity\Domain\Role;
use Foresi\Party\Application\View\ContactPartLists;
use Foresi\Party\Domain\Address;
use Foresi\Party\Domain\Party;
use Foresi\Party\Domain\PartyKind;
use Foresi\Party\Domain\PartyRole;
use Foresi\Tests\Identity\Support\SignedInBrowser;
use Foresi\Tests\Ui\Support\ListPageAssertions;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * The contact persons, the addresses and the bank accounts of a contact are each a list with
 * views (docs/design/list-pages.md, rule 10): one list for every contact, whose tab its links
 * and forms keep.
 */
final class ContactPartListsTest extends WebTestCase
{
    use ListPageAssertions;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $browser = new SignedInBrowser($this->client, self::getContainer()->get('doctrine.orm.entity_manager'));
        $browser->seed('en', Role::Owner);
        $browser->signIn();
    }

    public function testEachTableIsAListWithViews(): void
    {
        $lists = self::getContainer()->get(ContactPartLists::class);
        self::assertListWithViews($lists, 'party.contact_people', ['name', 'position', 'primary'], ['all' => false]);
        self::assertListWithViews($lists, 'party.addresses', ['type', 'label', 'address'], ['all' => false]);
        self::assertListWithViews($lists, 'party.bank_accounts', ['iban', 'bic', 'label', 'primary'], ['all' => false]);
    }

    public function testTheAddressesKeepTheirTabInTheToolbarAndTheBuilder(): void
    {
        $company = $this->party('Example Company');
        $path = '/contacts/'.$company->id().'?tab=addresses';

        $crawler = $this->client->request('GET', $path);
        self::assertResponseIsSuccessful();
        self::assertListTable($crawler, '[data-contact-addresses]', ['tab' => 'addresses', 'widths' => '']);
        self::assertSame(['Billing'], $this->firstCells($crawler, '[data-contact-addresses]'));
        // The search goes to the contact, on its tab.
        $search = $crawler->filter('[data-contact-addresses] form[role="search"]');
        self::assertSame('/contacts/'.$company->id(), $search->attr('action'));
        self::assertSame('addresses', $search->filter('input[name="tab"]')->attr('value'));

        self::assertSame(['Billing'], $this->firstCells(self::applyBuilder($this->client, $path, 'address', 'Example City'), '[data-contact-addresses]'));
        self::assertSame('addresses', self::queryOf($this->client->getRequest()->getUri())['tab']);
        $crawler = self::applyBuilder($this->client, $path, 'address', 'Nowhere');
        self::assertSame([], $this->firstCells($crawler, '[data-contact-addresses]'));
        self::assertSelectorTextContains('[data-contact-addresses]', 'Nothing matches the filter');
    }

    public function testTheBankAccountsAreSearched(): void
    {
        $company = $this->party('Example Company');
        foreach (['CZ6508000000192000145399' => 'Main', 'DE89370400440532013000' => 'Euro'] as $number => $label) {
            $crawler = $this->client->request('GET', '/contacts/'.$company->id().'/bank-accounts/new');
            $this->client->submit($crawler->filter('#contact-account-form')->form(['number' => $number, 'label' => $label]));
        }

        $crawler = $this->client->request('GET', '/contacts/'.$company->id().'?tab=bank-accounts');
        self::assertListTable($crawler, '[data-contact-bank-accounts]', ['tab' => 'bank-accounts', 'widths' => '']);
        self::assertCount(2, $this->firstCells($crawler, '[data-contact-bank-accounts]'));

        $crawler = $this->client->request('GET', '/contacts/'.$company->id().'?tab=bank-accounts&q=Euro');
        self::assertSame(['DE89 3704 0044 0532 0130 00'], $this->firstCells($crawler, '[data-contact-bank-accounts]'));
    }

    public function testAContactWithoutPersonsOffersToAddOne(): void
    {
        $company = $this->party('Example Company');

        $crawler = $this->client->request('GET', '/contacts/'.$company->id().'?tab=contacts');
        self::assertCount(0, $crawler->filter('[data-contact-people]'));
        self::assertSelectorTextContains('main', 'There is no contact person yet.');
    }

    /**
     * @return list<string>
     */
    private function firstCells(Crawler $crawler, string $scope): array
    {
        return $crawler->filter($scope.' tbody tr')->each(static fn (Crawler $row): string => trim($row->filter('td, th')->eq($row->filter('td input[type="checkbox"]')->count() > 0 ? 1 : 0)->text()));
    }

    private function party(string $name): Party
    {
        // The fixture is set up by the application, not by the signed-in person.
        $tokens = self::getContainer()->get(TokenStorageInterface::class);
        $signedIn = $tokens->getToken();
        $tokens->setToken(null);
        $party = self::getContainer()->get(CreateParty::class)->create(PartyKind::SoleTrader, $name, null, null, '', '', [PartyRole::Customer], new Address('Example Street 1', 'Example City', '100 00', 'CZ'));
        $tokens->setToken($signedIn);

        return $party;
    }
}
