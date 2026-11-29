<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Import\Integration\Contacts\Infrastructure;

use Foresi\Party\Contract\Field\ContactExtension;
use Foresi\Tests\Identity\Support\SignedInBrowser;
use Foresi\Tests\Shared\Fixtures\Field\LentFields;
use Foresi\Tests\Support\Messenger\RunMessages;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\DomCrawler\Field\FileFormField;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * The value mapping of a custom select in the contacts import: a source value the
 * import does not know is assigned to one of the field's options, which the step
 * shows by their labels (the field definition's), not by their keys.
 */
final class CustomChoiceValuesScreenTest extends WebTestCase
{
    private KernelBrowser $client;
    private RunMessages $worker;
    private string $dir;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $container = self::getContainer();
        LentFields::lend($container, ContactExtension::RECORD);
        $browser = new SignedInBrowser($this->client, $container->get('doctrine.orm.entity_manager'));
        $transport = $container->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $transport);
        $this->worker = new RunMessages($transport, $container->get(MessageBusInterface::class));
        $this->dir = sys_get_temp_dir().'/foresi-import-values-'.bin2hex(random_bytes(6));
        mkdir($this->dir);

        $browser->seed('en');
        $browser->signIn();
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->dir);
        parent::tearDown();
    }

    public function testTheOptionsOfACustomSelectAreShownByTheirLabels(): void
    {
        $id = $this->upload("display_name;custom_test_fields_size\nExample Company;Huge\n");
        $this->worker->run();

        $crawler = $this->client->request('GET', '/imports/'.$id);

        self::assertResponseIsSuccessful();
        $section = $crawler->filter('section[aria-labelledby="values-custom_test_fields_size"]');
        self::assertCount(1, $section, 'the unknown value of the custom select is to be assigned');
        $options = $section->filter('select option')->each(static fn (Crawler $option): array => [(string) $option->attr('value'), trim($option->text())]);
        self::assertSame([['', 'Not assigned'], ['small', 'test.size.small'], ['large', 'test.size.large']], $options, 'the label keys, as the test environment has no translation of them');
    }

    private function upload(string $csv): string
    {
        $path = $this->dir.'/contacts.csv';
        file_put_contents($path, $csv);
        $crawler = $this->client->request('GET', '/imports/new?target=party');
        $form = $crawler->selectButton('Upload file')->form();
        $file = $form['file'];
        self::assertInstanceOf(FileFormField::class, $file);
        $file->upload($path);
        $this->client->submit($form);

        $location = (string) $this->client->getResponse()->headers->get('Location');
        self::assertMatchesRegularExpression('#^/imports/[0-9a-f-]{36}$#', $location);

        return substr($location, \strlen('/imports/'));
    }
}
