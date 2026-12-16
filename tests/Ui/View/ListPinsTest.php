<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Ui\View;

use Foresi\Shared\Application\View\ListDefinitions;
use Foresi\Tests\Identity\Support\SignedInBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * With the screens installed, every quick filter a list pins is one of its fields:
 * a list leaves out a pin only when the data source that gives the field is absent,
 * on an installation without Ui (ADR 0061).
 */
final class ListPinsTest extends WebTestCase
{
    public function testEveryListHasEveryFieldItPins(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $em = self::getContainer()->get('doctrine.orm.entity_manager');
        $browser = new SignedInBrowser($client, $em);
        $browser->seed('en');
        $browser->signIn();

        $unavailable = [];
        foreach (self::getContainer()->get(ListDefinitions::class)->all() as $key => $list) {
            foreach ($list->unavailable as $name) {
                $unavailable[] = $key.': '.$name;
            }
            foreach ($list->unavailableViews as $slug) {
                $unavailable[] = $key.': view '.$slug;
            }
        }

        self::assertSame([], $unavailable);
    }
}
