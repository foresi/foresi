<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Ui\View;

use Foresi\Shared\Application\View\Field;
use Foresi\Shared\Application\View\ListDefinitions;
use Foresi\Shared\Application\View\ListDefinitionSource;
use Foresi\Shared\Infrastructure\View\Api\ViewJson;
use Foresi\Tests\Identity\Support\SignedInBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DependencyInjection\Kernel\BundleInterface;

/**
 * Every list keeps its fields, its columns and its default views while the data of its
 * attributes moves from the screens (Ui's data sources) to Shared's list attributes: what the
 * API and the filters read of a list is compared with list-fields.json, taken with every
 * module installed before the first one moved.
 *
 * A change of a list that is meant, such as a new attribute, writes the file again with
 * FORESI_LIST_FIELDS=write; its diff then shows what the change does to the lists.
 *
 * Each list is kept with the module that declares it. Where some modules are not installed, as a
 * module's own tests run, every list of an installed module must still be there; its fields are
 * compared only where every module is installed, as other modules contribute fields to it.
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

        $definitions = self::getContainer()->get(ListDefinitions::class);
        $owners = $this->owners($definitions);
        $json = self::getContainer()->get(ViewJson::class);
        $lists = [];
        foreach ($definitions->all() as $key => $list) {
            $lists[$key] = [
                'module' => $owners[$key],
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
        $installed = $this->installedModules();
        $expected = [];
        $absent = [];
        foreach ($taken as $key => $list) {
            \assert(\is_array($list) && \is_string($list['module'] ?? null));
            if (\in_array($list['module'], $installed, true)) {
                $expected[] = $key;
            } else {
                $absent[] = $list['module'];
            }
        }
        $missing = array_values(array_diff($expected, array_keys($lists)));
        self::assertSame([], $missing, 'A list of an installed module is gone.');

        if ([] === $absent) {
            self::assertSame((string) file_get_contents(self::FILE), $actual);
        }
        // Without some modules, a list's fields that those modules contribute are not there:
        // every module's list is still there, and its fields are compared where all are installed.
    }

    /**
     * The namespace of the module that declares each list, such as "Foresi\\Invoicing".
     *
     * @return array<string, string>
     */
    private function owners(ListDefinitions $definitions): array
    {
        $sources = new \ReflectionProperty(ListDefinitions::class, 'sources')->getValue($definitions);
        \assert(is_iterable($sources));
        $owners = [];
        foreach ($sources as $source) {
            self::assertInstanceOf(ListDefinitionSource::class, $source);
            foreach ($source->lists() as $list) {
                $owners[$list->key] = $this->module($source::class);
            }
        }

        return $owners;
    }

    /**
     * @return list<string> the namespaces of the installed modules
     */
    private function installedModules(): array
    {
        return array_values(array_map(static fn (BundleInterface $bundle): string => $bundle->getNamespace(), self::$kernel?->getBundles() ?? []));
    }

    private function module(string $class): string
    {
        $owner = '';
        foreach ($this->installedModules() as $namespace) {
            if (str_starts_with($class, $namespace.'\\') && \strlen($namespace) > \strlen($owner)) {
                $owner = $namespace;
            }
        }
        self::assertNotSame('', $owner, \sprintf('%s belongs to no installed module.', $class));

        return $owner;
    }
}
