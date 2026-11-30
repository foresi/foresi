<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Shared\Infrastructure\Console;

use Foresi\Shared\Contract\Language\Languages;
use Foresi\Shared\Contract\ModuleApi;
use Foresi\Shared\Domain\Module\ModuleGraph;
use Foresi\Shared\Infrastructure\Module\InstalledModules;
use Foresi\Shared\Infrastructure\Module\ModuleApiCheck;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Whether the installed modules are written for the module API this Foresi
 * provides, or, with --api, for the one an upgrade would bring (ADR 0044). The
 * exit code is non-zero when one is not. The deployment runs it after
 * composer install and before the migrations.
 */
#[AsCommand(
    name: 'app:modules:check',
    description: 'Check that the installed modules are written for the module API of this Foresi, or of the version given',
    help: <<<'HELP'
    Checks that every installed module is written for the module API this Foresi provides, or for the
    version given with --api. Run it in CI for a module, and before an upgrade with the version the
    upgrade brings. The deploy runs it after composer install and before the migrations, so an
    incompatible module never touches the database. It is read-only and safe to repeat. It exits with 1
    and names each module that does not fit, and with 2 when --api is not a version. A module that is not
    translated to a language this Foresi offers is only a warning: its texts are in English there.

      bin/console app:modules:check --api=2.0
    HELP,
)]
final readonly class ModulesCheckCommand
{
    public function __construct(private InstalledModules $modules, private Languages $languages)
    {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Option(description: 'The module API version to check against, such as 4.0; the one this Foresi provides when left out')]
        string $api = ModuleApi::VERSION,
    ): int {
        $graph = $this->modules->graph();
        try {
            $problems = ModuleApiCheck::problems($graph, $api);
        } catch (\UnexpectedValueException) {
            $io->error(\sprintf('"%s" is not a version such as 2.0.', $api));

            return Command::INVALID;
        }
        if ([] !== $problems) {
            $io->error(\sprintf('These modules are not written for the module API %s:', $api));
            $io->listing($problems);

            return Command::FAILURE;
        }
        $io->success(\sprintf('All %d installed modules are written for the module API %s.', \count($graph->all()), $api));

        $untranslated = $this->untranslated($graph);
        if ([] !== $untranslated) {
            $io->warning('These modules are not translated to a language this Foresi offers; their texts are in English there:');
            $io->listing($untranslated);
        }

        return Command::SUCCESS;
    }

    /**
     * @return list<string>
     */
    private function untranslated(ModuleGraph $graph): array
    {
        $missing = [];
        foreach ($graph->all() as $module) {
            $directory = InstalledModules::directoryOf($module).'/translations';
            if (!is_dir($directory)) {
                continue;
            }
            $codes = [];
            foreach ($this->languages->all() as $language) {
                $catalogues = glob($directory.'/messages*.'.$language->code.'.yaml');
                if ([] === $catalogues || false === $catalogues) {
                    $codes[] = $language->code;
                }
            }
            if ([] !== $codes) {
                $missing[] = \sprintf('%s (%s): %s', $module->id->value, $module->package, implode(', ', $codes));
            }
        }

        return $missing;
    }
}
