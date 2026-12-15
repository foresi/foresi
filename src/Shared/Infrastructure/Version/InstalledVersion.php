<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Shared\Infrastructure\Version;

use Composer\InstalledVersions;
use Symfony\Component\Config\Resource\FileExistenceResource;
use Symfony\Component\Config\Resource\FileResource;
use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * The version of this installation, the parameter app.version: shown by /health, the MCP server
 * and the electronic documents. A release cuts its version when it is published, after the commit
 * is on main, so no committed file can know it; whatever builds an installation writes it into
 * the file VERSION instead: the source archive of a release, the Docker image, the binary and
 * ops/deploy.sh.
 *
 * Without that file the version is Composer's, of foresi/foresi or, in a project that requires the
 * packages, of foresi/shared, when Composer installed a release; otherwise it
 * says what the checkout is, never a number it is not: the branch and the commit, such as
 * dev-main@26e3f59fe1a2, from the file REVISION when there is one.
 */
#[Exclude]
final readonly class InstalledVersion
{
    /** The file with the version, at the root of the installation. */
    public const string FILE = 'VERSION';

    /** The file with the commit, written by ops/deploy.sh, the Docker image and the binary. */
    public const string REVISION = 'REVISION';

    private const string PROJECT = 'foresi/foresi';

    /** The package of this class, versioned with every release. */
    private const string PACKAGE = 'foresi/shared';

    /** What Composer calls the root package when it can find no version for it. */
    private const string UNKNOWN = '+no-version-set';

    private const int COMMIT_LENGTH = 12;

    private function __construct()
    {
    }

    /** The parameter that holds the version. */
    public const string PARAMETER = 'app.version';

    /**
     * Sets the parameter, when the container is compiled; it is compiled again when VERSION or
     * REVISION appears or changes.
     */
    public static function register(ContainerBuilder $builder): void
    {
        $projectDir = $builder->getParameter('kernel.project_dir');
        foreach ([self::FILE, self::REVISION] as $file) {
            $path = $projectDir.'/'.$file;
            $builder->addResource(is_file($path) ? new FileResource($path) : new FileExistenceResource($path));
        }
        $builder->setParameter(self::PARAMETER, self::of($projectDir));
    }

    public static function of(string $projectDir): string
    {
        $root = InstalledVersions::getRootPackage();
        // An instance that requires the packages of a release (ADR 0034) is a project of its own.
        if (self::PROJECT !== $root['name'] && InstalledVersions::isInstalled(self::PACKAGE)) {
            return self::resolve($projectDir, (string) InstalledVersions::getPrettyVersion(self::PACKAGE), InstalledVersions::getReference(self::PACKAGE));
        }

        return self::resolve($projectDir, $root['pretty_version'], $root['reference']);
    }

    /**
     * @param string      $composerVersion the root package's pretty version, as Composer installed it
     * @param string|null $reference       the commit Composer installed it from
     */
    public static function resolve(string $projectDir, string $composerVersion, ?string $reference): string
    {
        $version = self::read($projectDir.'/'.self::FILE);
        if (null !== $version) {
            return ltrim($version, 'v');
        }
        $development = str_starts_with($composerVersion, 'dev-') || str_ends_with($composerVersion, '-dev');
        $unknown = str_contains($composerVersion, self::UNKNOWN);
        if (!$development && !$unknown) {
            return ltrim($composerVersion, 'v');
        }
        $commit = self::read($projectDir.'/'.self::REVISION) ?? ($unknown ? null : $reference);
        // A detached checkout, as in CI, is a branch Composer names after its commit.
        $detached = null !== $reference && '' !== $reference && 'dev-'.$reference === $composerVersion;
        $name = $unknown || $detached ? 'dev' : $composerVersion;

        return null === $commit || '' === $commit ? $name : $name.'@'.substr($commit, 0, self::COMMIT_LENGTH);
    }

    private static function read(string $file): ?string
    {
        if (!is_file($file)) {
            return null;
        }
        $content = trim((string) file_get_contents($file));

        return '' === $content ? null : $content;
    }
}
