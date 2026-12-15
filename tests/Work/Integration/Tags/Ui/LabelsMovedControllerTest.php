<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Work\Integration\Tags\Ui;

use Foresi\Tests\Identity\Support\SignedInBrowser;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The labels of the tasks became the firm's tags (spec 36.18): their old screen
 * and its pages answer with the tags in Settings, and Settings names the tags once.
 */
final class LabelsMovedControllerTest extends WebTestCase
{
    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $browser = new SignedInBrowser($this->client, self::getContainer()->get('doctrine.orm.entity_manager'));
        $browser->seed();
        $browser->signIn();
    }

    public function testTheOldScreenOfTheLabelsMovedToTheTags(): void
    {
        foreach (['/settings/labels', '/settings/labels/new', '/settings/labels/0193a000-0000-7000-8000-000000000001/edit'] as $path) {
            $this->client->request('GET', $path);
            self::assertResponseRedirects('/settings/tags', 301, $path);
        }
    }

    public function testSettingsNamesTheTagsOnce(): void
    {
        $crawler = $this->client->request('GET', '/settings/tags');
        self::assertResponseIsSuccessful();

        self::assertCount(1, $crawler->filter('a[data-nav-sync][href="/settings/tags"]'), 'one item of the Settings navigation');
        self::assertCount(0, $crawler->filter('a[href^="/settings/labels"]'));
    }
}
