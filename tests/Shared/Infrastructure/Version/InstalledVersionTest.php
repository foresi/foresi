<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Shared\Infrastructure\Version;

use Foresi\Shared\Infrastructure\Version\InstalledVersion;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Resource\FileExistenceResource;
use Symfony\Component\Config\Resource\FileResource;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Filesystem\Filesystem;

final class InstalledVersionTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/foresi-version-'.bin2hex(random_bytes(6));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->dir);
    }

    public function testTheFileOfTheReleaseWins(): void
    {
        file_put_contents($this->dir.'/VERSION', "v0.14.3\n");
        file_put_contents($this->dir.'/REVISION', "26e3f59fe1a2b3c4\n");

        self::assertSame('0.14.3', InstalledVersion::resolve($this->dir, 'dev-main', 'ce9de9a4f5e9'));
    }

    public function testTheContainerHoldsItAndIsCompiledAgainWhenTheFilesChange(): void
    {
        file_put_contents($this->dir.'/VERSION', "0.14.3\n");
        $builder = new ContainerBuilder();
        $builder->setParameter('kernel.project_dir', $this->dir);

        InstalledVersion::register($builder);

        self::assertSame('0.14.3', $builder->getParameter('app.version'));
        $watched = array_map(strval(...), $builder->getResources());
        self::assertContains((string) new FileResource($this->dir.'/VERSION'), $watched);
        self::assertContains((string) new FileExistenceResource($this->dir.'/REVISION'), $watched);
    }

    /**
     * @param array<string, string> $files
     */
    #[DataProvider('installations')]
    public function testWithoutTheFileComposerOrTheCheckoutTellsIt(array $files, string $composerVersion, ?string $reference, string $expected): void
    {
        foreach ($files as $name => $content) {
            file_put_contents($this->dir.'/'.$name, $content);
        }

        self::assertSame($expected, InstalledVersion::resolve($this->dir, $composerVersion, $reference));
    }

    /**
     * @return iterable<string, array{array<string, string>, string, ?string, string}>
     */
    public static function installations(): iterable
    {
        yield 'a release installed by Composer' => [[], 'v0.14.2', 'abc', '0.14.2'];
        yield 'a release without the v' => [[], '0.14.2', null, '0.14.2'];
        yield 'an empty file is no version' => [['VERSION' => " \n"], '0.14.2', null, '0.14.2'];
        yield 'a branch and its commit' => [[], 'dev-main', 'ce9de9a4f5e921c08dcf', 'dev-main@ce9de9a4f5e9'];
        yield 'a branch alias' => [[], '0.15.x-dev', 'ce9de9a4f5e921c08dcf', '0.15.x-dev@ce9de9a4f5e9'];
        yield 'a detached commit, as in CI' => [[], 'dev-d3d261e3601259ae3d6b', 'd3d261e3601259ae3d6b', 'dev@d3d261e36012'];
        yield 'a branch without a commit' => [[], 'dev-main', null, 'dev-main'];
        yield 'a branch with an empty commit' => [[], 'dev-main', '', 'dev-main'];
        yield 'the deployed commit wins over Composer\'s' => [['REVISION' => "26e3f59fe1a2b3c4d5\n"], 'dev-main', 'ce9de9a4f5e9', 'dev-main@26e3f59fe1a2'];
        yield 'no git: no number Composer made up' => [[], '1.0.0+no-version-set', 'ce9de9a4f5e9', 'dev'];
        yield 'no git, with the commit of the build' => [['REVISION' => "26e3f59fe1a2b3c4d5\n"], '1.0.0+no-version-set', null, 'dev@26e3f59fe1a2'];
    }
}
