<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Ui\View;

use Foresi\Shared\Application\View\Field;
use Foresi\Shared\Application\View\ListDefinitions;
use Foresi\Shared\Infrastructure\View\Api\ViewJson;
use Foresi\Tests\Identity\Support\SignedInBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Every list keeps its fields, its columns and its default views while the data of its
 * attributes moves from the screens (Ui's data sources) to Shared's list attributes: what the
 * API and the filters read of a list is compared with list-fields.json, taken with every
 * module installed before the first one moved.
 *
 * A change of a list that is meant, such as a new attribute, writes the file again with
 * FORESI_LIST_FIELDS=write; its diff then shows what the change does to the lists. An
 * installation without some of the modules, as a module's own tests run, has other lists and
 * skips the comparison.
 */
final class ListFieldsParityTest extends WebTestCase
{
    private const string FILE = __DIR__.'/list-fields.json';

    public function testEveryListKeepsItsFieldsColumnsAndDefaultViews(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $em = self::getContainer()->get('doctrine.orm.entity_manager');
        $browser = new SignedInBrowser($client, $em);
        $browser->seed('en');
        $browser->signIn();

        $json = self::getContainer()->get(ViewJson::class);
        $lists = [];
        foreach (self::getContainer()->get(ListDefinitions::class)->all() as $key => $list) {
            $lists[$key] = [
                ...$json->list($list),
                // What the filters compile, which the API does not show.
                'compiled' => array_map(static fn (Field $field): array => [
                    'key' => $field->key,
                    'aliases' => $field->aliases,
                    'expression' => $field->expression,
                    'within' => $field->within,
                    'scale' => $field->scale,
                    'source' => $field->source,
                    'option_labels' => $field->optionLabels,
                    'group' => $field->group,
                ], array_values($list->fields)),
                'unavailable' => $list->unavailable,
                'unavailable_views' => $list->unavailableViews,
            ];
        }
        ksort($lists);
        $actual = json_encode($lists, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR)."\n";

        if ('write' === getenv('FORESI_LIST_FIELDS')) {
            file_put_contents(self::FILE, $actual);
        }
        self::assertFileExists(self::FILE);
        $taken = json_decode((string) file_get_contents(self::FILE), true, flags: \JSON_THROW_ON_ERROR);
        \assert(\is_array($taken));
        $missing = array_diff(array_keys($taken), array_keys($lists));
        if ([] !== $missing) {
            self::markTestSkipped('The lists were taken with every module installed; this installation lacks '.implode(', ', $missing).'.');
        }
        self::assertSame((string) file_get_contents(self::FILE), $actual);
    }
}
