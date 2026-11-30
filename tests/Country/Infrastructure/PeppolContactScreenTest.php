<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Country\Infrastructure;

use Foresi\Identity\Domain\Role;
use Foresi\Party\Contract\Field\ContactExtension;
use Foresi\Party\Domain\Address;
use Foresi\Party\Domain\AddressType;
use Foresi\Party\Domain\LegalEntity;
use Foresi\Party\Domain\Party;
use Foresi\Party\Domain\PartyAddress;
use Foresi\Party\Domain\PartyKind;
use Foresi\Party\Domain\RegistrationNumber;
use Foresi\Party\Domain\VatStatus;
use Foresi\Shared\Contract\Field\Fields;
use Foresi\Tests\Identity\Support\SignedInBrowser;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The Peppol address in the form and on the page of a contact.
 */
final class PeppolContactScreenTest extends WebTestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function schemes(): iterable
    {
        yield 'a code PHP keys as an int' => ['9929', 'Czechia, VAT number (9929)'];
        yield 'a code with a leading zero' => ['0088', 'Global Location Number (GLN) (0088)'];
    }

    #[DataProvider('schemes')]
    public function testTheAddressIsSavedAndShownAgain(string $scheme, string $label): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $browser = new SignedInBrowser($client, self::getContainer()->get('doctrine.orm.entity_manager'));
        $browser->seed(role: Role::Member);
        $browser->em()->persist(new LegalEntity('Example Firm s.r.o.', new RegistrationNumber('CZ', '12345695'), null, new Address('Example Street 1', 'Example City', '100 00', 'CZ'), VatStatus::NotRegistered, ''));
        $contact = new Party(PartyKind::Person, 'Example Person', null, null, '');
        $browser->em()->persist($contact);
        $browser->em()->persist(new PartyAddress($contact, AddressType::Billing, new Address('Example Street 1', 'Example City', '100 00', 'CZ')));
        $browser->em()->flush();
        $browser->signIn();

        $crawler = $client->request('GET', '/contacts/'.$contact->id().'/edit');
        self::assertResponseIsSuccessful();
        $form = $crawler->filter('main form')->form();
        $values = $form->getPhpValues();
        $values['custom_fields'] = ['country_peppol_scheme' => $scheme, 'country_peppol_id' => '1548079098355'];
        $client->request('POST', $form->getUri(), $values);

        self::assertResponseRedirects('/contacts/'.$contact->id());
        $fields = self::getContainer()->get(Fields::class);
        self::assertSame($scheme, $fields->value(ContactExtension::RECORD, $contact->id(), 'country_peppol_scheme'));

        $crawler = $client->request('GET', '/contacts/'.$contact->id());
        self::assertStringContainsString($label, $crawler->filter('[data-custom-fields]')->text());
        self::assertStringContainsString('1548079098355', $crawler->filter('[data-custom-fields]')->text());
        $crawler = $client->request('GET', '/contacts/'.$contact->id().'/edit');
        $select = $crawler->filter('select[name="custom_fields[country_peppol_scheme]"]');
        self::assertCount(84, $select->filter('option'), 'every scheme and none');
        self::assertSame([$scheme], $select->filter('option[selected]')->extract(['value']));
    }
}
