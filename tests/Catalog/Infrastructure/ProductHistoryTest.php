<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Catalog\Infrastructure;

use Doctrine\ORM\EntityManagerInterface;
use Foresi\Audit\Domain\ActorKind;
use Foresi\Audit\Domain\AuditAction;
use Foresi\Audit\Domain\AuditEntry;
use Foresi\Catalog\Contract\Field\ProductExtension;
use Foresi\Catalog\Domain\Product;
use Foresi\Identity\Domain\Role;
use Foresi\Identity\Domain\User;
use Foresi\Tests\Identity\Support\IdentityFixtures;
use Foresi\Tests\Identity\Support\SignedInBrowser;
use Foresi\Tests\Shared\Fixtures\Field\FixtureNoteFields;
use Foresi\Tests\Shared\Fixtures\Field\LentFields;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * The history of a product, the last card of its detail: its built-in fields by
 * their labels, its custom fields (ADR 0045) by the labels of their definitions,
 * and its archiving and restoring.
 */
final class ProductHistoryTest extends WebTestCase
{
    private KernelBrowser $client;
    private SignedInBrowser $browser;
    private EntityManagerInterface $em;
    private User $user;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->em = self::getContainer()->get('doctrine.orm.entity_manager');
        $this->browser = new SignedInBrowser($this->client, $this->em);
        LentFields::lend(self::getContainer(), ProductExtension::RECORD);
    }

    public function testBuiltInAndCustomFieldsAreToldByTheirLabelsInTheLanguageOfThePerson(): void
    {
        $id = $this->product();
        $edit = $this->client->request('GET', '/catalog/products/'.$id.'/edit')->filter('#product-form')->form();
        $this->client->submit($edit, ['name' => 'Roof inspection', 'unit' => 'hour', 'description' => 'Two roofs.']);
        self::assertResponseRedirects();
        $this->entry($id, FixtureNoteFields::class, ['size' => [null, 'large'], 'code' => ['A', 'B']], '2030-01-01 10:00:00');
        // Two properties of one label, beside a custom field of the same save.
        $this->entry($id, Product::class, ['unitPriceMinor' => [1, 2], 'currency' => ['CZK', 'EUR'], 'billingKind' => ['a', 'b'], 'recurrenceUnit' => ['a', 'b'], 'interval' => [1, 2], 'cycles' => [1, 2]], '2030-01-02 10:00:00');
        $this->entry($id, FixtureNoteFields::class, ['seats' => [1, 2]], '2030-01-02 10:00:00');

        $crawler = $this->client->request('GET', '/catalog/products/'.$id);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('History', $crawler->filter('main')->text());
        self::assertSame([
            'Example Company: Changed Price per unit, Currency, Billing, Period, Number of periods, test.field.seats',
            'Example Company: Changed test.field.size, test.field.code',
            'Example Company: Changed Name, Description, Unit',
            'Example Company: Created the product',
        ], $this->texts($crawler));

        $this->em->find(User::class, $this->user->id())?->changeLocale('cs');
        $this->em->flush();
        self::assertSame([
            'Example Company: Změna: Cena za jednotku, Měna, Fakturace, Období, Počet období, test.field.seats',
            'Example Company: Změna: test.field.size, test.field.code',
            'Example Company: Změna: Název, Popis, Jednotka',
            'Example Company: Produkt vytvořen',
        ], $this->texts($this->client->request('GET', '/catalog/products/'.$id)));
    }

    public function testArchivingAndRestoringAreToldAndAChangeByNobodyIsTheSystems(): void
    {
        $id = $this->product();
        $this->client->submit($this->client->request('GET', '/catalog/products/'.$id)->filter('[data-product-archive]')->form());
        $this->client->submit($this->client->request('GET', '/catalog/products/'.$id)->filter('[data-product-restore]')->form());
        $this->entry($id, Product::class, ['name' => ['A', 'B']], '2030-01-01 10:00:00', null);

        self::assertSame([
            'System: Changed Name',
            'Example Company: Restored the product',
            'Example Company: Archived the product',
            'Example Company: Created the product',
        ], $this->texts($this->client->request('GET', '/catalog/products/'.$id)));
    }

    public function testAGuestIsRefused(): void
    {
        $id = $this->product();
        $guest = $this->browser->fixtures->user('guest@example.com');
        $this->browser->fixtures->join($guest, Role::Guest);
        $this->client->getCookieJar()->clear();
        $this->client->submit($this->client->request('GET', '/login')->filter('form button[type="submit"]')->form(['_username' => 'guest@example.com', '_password' => IdentityFixtures::PASSWORD]));

        $this->client->request('GET', '/catalog/products/'.$id);
        self::assertResponseStatusCodeSame(403);
    }

    private function product(): string
    {
        $this->user = $this->browser->seed();
        $this->browser->signIn();
        $this->client->submit($this->client->request('GET', '/catalog/products/new')->filter('#product-form')->form(['name' => 'Roof audit', 'unit' => 'piece', 'billingKind' => 'one_off']));
        $id = $this->em->getConnection()->fetchOne('SELECT id FROM catalog_product');
        self::assertIsString($id);

        return $id;
    }

    /**
     * A change of the product or of its custom fields, as the extension of a module
     * records it: the lent ones are kept under their own test-only record.
     *
     * @param class-string                $class
     * @param array<string, array<mixed>> $changes
     */
    private function entry(string $product, string $class, array $changes, string $at, ?string $user = ''): void
    {
        $this->em->persist(new AuditEntry($class, $product, AuditAction::Updated, $changes, '' === $user ? $this->user->id() : $user, ActorKind::User, new \DateTimeImmutable($at), null, Product::class, $product));
        $this->em->flush();
    }

    /**
     * @return list<string>
     */
    private function texts(Crawler $crawler): array
    {
        return $crawler->filter('[data-product-history] li > span')->each(static fn (Crawler $text): string => trim($text->text()));
    }
}
