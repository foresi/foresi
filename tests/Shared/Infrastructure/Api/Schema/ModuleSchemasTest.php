<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Shared\Infrastructure\Api\Schema;

use Foresi\Shared\Domain\Module\ModuleNamespace;
use Foresi\Shared\Infrastructure\Api\Schema\ModuleSchemaFile;
use Foresi\Shared\Infrastructure\Api\Schema\ModuleSchemas;
use Foresi\Shared\Infrastructure\Api\Schema\ModuleSchemasPass;
use Foresi\Shared\SharedBundle;
use Foresi\Tests\Shared\Fixtures\ModuleIntegration\Alpha\AlphaBundle;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\Filesystem\Filesystem;

/**
 * The rules of a module's config/api/schemas.yaml (ADR 0052) and how the pass
 * collects the files of the installed modules.
 */
final class ModuleSchemasTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/foresi-schemas-'.bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->directory);
    }

    public function testReadsTheSchemasOfAModuleByName(): void
    {
        $file = $this->file('vat', "components:\n    schemas:\n        VatThing: { type: object }\n        VatOther: { type: string }\n");

        self::assertSame(['VatThing' => ['type' => 'object'], 'VatOther' => ['type' => 'string']], ModuleSchemaFile::read($file, ModuleNamespace::of('Foresi\\Vat\\')));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function notOnlySchemas(): iterable
    {
        yield 'paths' => ["components:\n    schemas: {}\npaths: {}\n"];
        yield 'info' => ["info: { title: x }\n"];
        yield 'security schemes' => ["components:\n    schemas: {}\n    securitySchemes: {}\n"];
        yield 'no schemas' => ["components: {}\n"];
        yield 'empty' => [''];
    }

    #[DataProvider('notOnlySchemas')]
    public function testAFileHoldsOnlyComponentsSchemas(string $content): void
    {
        $this->expectExceptionMessageIsOrContains('hold only components.schemas');

        ModuleSchemaFile::read($this->file('vat', $content), ModuleNamespace::of('Foresi\\Vat\\'));
    }

    public function testAModuleOfAnotherVendorPrefixesItsSchemasWithItsId(): void
    {
        $namespace = ModuleNamespace::of('Acme\\Boats\\');
        self::assertArrayHasKey('AcmeBoatsBoat', ModuleSchemaFile::read($this->file('boats', "components:\n    schemas:\n        AcmeBoatsBoat: { type: object }\n"), $namespace));

        $this->expectExceptionMessageIsOrContains('starts with its id, such as "AcmeBoatsItem"');
        ModuleSchemaFile::read($this->file('boats-2', "components:\n    schemas:\n        Boat: { type: object }\n"), $namespace);
    }

    public function testANameIsStudlyCase(): void
    {
        $this->expectExceptionMessageIsOrContains('a name is StudlyCase');

        ModuleSchemaFile::read($this->file('vat', "components:\n    schemas:\n        vat_thing: { type: object }\n"), ModuleNamespace::of('Foresi\\Vat\\'));
    }

    public function testTwoModulesNamingOneSchemaStopTheBuildWithBothIds(): void
    {
        $this->file('shared', "components:\n    schemas:\n        Thing: { type: object }\n");
        $this->file('alpha', "components:\n    schemas:\n        Thing: { type: string }\n");

        $this->expectExceptionMessageIsOrContains('The modules "shared" and "alpha" both name the OpenAPI schema "Thing".');
        new ModuleSchemasPass()->process($this->container());
    }

    public function testThePassHandsTheSchemasToTheDescriberInModuleOrder(): void
    {
        $this->file('shared', "components:\n    schemas:\n        SharedThing: { type: object }\n");
        $this->file('alpha', "components:\n    schemas:\n        AlphaThing: { type: string }\n");
        $container = $this->container();

        new ModuleSchemasPass()->process($container);

        $schemas = $container->getDefinition(ModuleSchemas::class)->getArgument('$schemas');
        self::assertIsArray($schemas);
        self::assertSame(['SharedThing', 'AlphaThing'], array_keys($schemas));
    }

    public function testTheSharedBundleRegistersThePass(): void
    {
        $container = new ContainerBuilder();
        new SharedBundle()->build($container);

        $passes = array_map(static fn (object $pass): string => $pass::class, $container->getCompilerPassConfig()->getBeforeOptimizationPasses());
        self::assertContains(ModuleSchemasPass::class, $passes);
    }

    private function container(): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.bundles', ['FrameworkBundle' => \stdClass::class, 'SharedBundle' => SharedBundle::class, 'AlphaBundle' => AlphaBundle::class]);
        $container->setParameter('kernel.bundles_metadata', [
            'FrameworkBundle' => ['path' => $this->directory.'/framework'],
            'SharedBundle' => ['path' => $this->directory.'/shared'],
            'AlphaBundle' => ['path' => $this->directory.'/alpha'],
        ]);
        $container->setDefinition(ModuleSchemas::class, new Definition(ModuleSchemas::class));

        return $container;
    }

    private function file(string $module, string $content): string
    {
        $file = $this->directory.'/'.$module.'/'.ModuleSchemaFile::PATH;
        new Filesystem()->dumpFile($file, $content);

        return $file;
    }
}
