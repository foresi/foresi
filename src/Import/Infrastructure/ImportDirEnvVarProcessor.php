<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Import\Infrastructure;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\EnvVarProcessorInterface;
use Symfony\Component\DependencyInjection\Exception\RuntimeException;

/**
 * `%env(import_dir:APP_IMPORT_DIR)%`: the directory of the uploaded import
 * sources. A relative path is read from the release, as APP_SHARE_DIR is, and an
 * absolute one, such as a data volume, stays as it is. Empty keeps the
 * directory every installation had before it could be set: var/imports.
 */
final readonly class ImportDirEnvVarProcessor implements EnvVarProcessorInterface
{
    public const string DEFAULT = 'var/imports';

    public function __construct(
        #[Autowire(param: 'kernel.project_dir')]
        private string $projectDir,
    ) {
    }

    public function getEnv(string $prefix, string $name, \Closure $getEnv): string
    {
        $value = $getEnv($name);
        $value = \is_string($value) ? rtrim(trim($value), '/') : throw new RuntimeException(\sprintf('The environment variable %s must be a string.', $name));
        if ('' === $value) {
            $value = self::DEFAULT;
        }

        return str_starts_with($value, '/') ? $value : $this->projectDir.'/'.$value;
    }

    public static function getProvidedTypes(): array
    {
        return ['import_dir' => 'string'];
    }
}
