<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Shared\Infrastructure\Module;

use Foresi\Shared\Domain\Module\ModuleGraph;
use Foresi\Shared\Domain\Module\ModuleKind;
use Foresi\Shared\Domain\Module\ModuleManifest;
use Foresi\Shared\Infrastructure\Module\InstalledModules;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * The core knows nothing about the modules on top of it: none of its code,
 * configuration, templates or translations names a word that belongs to a
 * module. The words of each installed module come from the module itself
 * (its id, the resources of its scopes, the names of its MCP tools and of its
 * API schemas), so a new module is guarded without a change here.
 *
 * A word is matched whole and whatever its case, also as a part of a
 * snake_case or kebab-case name ("invoice" in "invoice_send"). Comments and
 * migrations do not count. What the core may say nevertheless is in
 * core-vocabulary.yaml, each with the reason.
 */
final class CoreVocabularyTest extends TestCase
{
    private const string ALLOWED = __DIR__.'/core-vocabulary.yaml';
    private const array EXTENSIONS = ['php', 'twig', 'yaml', 'js', 'css'];

    public function testTheCoreNamesNoWordOfAModule(): void
    {
        $words = $this->words($this->graph());
        $allowed = $this->allowed();
        $found = [];
        foreach ($this->coreFiles($this->graph()) as $name => $file) {
            foreach (self::wordsIn(self::withoutComments($file), array_keys($words)) as $word) {
                if ([] === array_filter($allowed, static fn (array $entry): bool => self::allows($entry, $word, $name))) {
                    $found[] = \sprintf('%s: "%s" belongs to the module %s', $name, $word, $words[$word]);
                }
            }
        }

        self::assertSame([], $found, 'Move it to the module, or allow it with a reason in '.self::ALLOWED);
    }

    public function testEveryAllowanceIsUsedAndHasAReason(): void
    {
        $graph = $this->graph();
        $guarded = array_keys($this->words($graph));
        $uses = [];
        foreach ($this->coreFiles($graph) as $name => $file) {
            foreach (self::wordsIn(self::withoutComments($file), $guarded) as $word) {
                $uses[$word][] = $name;
            }
        }
        $unused = [];
        foreach ($this->allowed() as $entry) {
            self::assertNotSame('', trim($entry['reason']));
            // Only when the parts of the core the entry is about are installed and its words are guarded.
            if ($entry['words'] !== array_values(array_intersect($entry['words'], $guarded)) || !array_all($entry['in'], $this->installed(...))) {
                continue;
            }
            foreach ($entry['words'] as $word) {
                if (!array_any($uses[$word] ?? [], static fn (string $name): bool => self::allows($entry, $word, $name))) {
                    $unused[] = $word;
                }
            }
            foreach ($entry['in'] as $glob) {
                if (!array_any($entry['words'], static fn (string $word): bool => array_any($uses[$word] ?? [], static fn (string $name): bool => fnmatch($glob, $name)))) {
                    $unused[] = implode(', ', $entry['words']).' in '.$glob;
                }
            }
        }

        self::assertSame([], $unused, 'Nothing uses it any more, so take it out of '.self::ALLOWED);
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('texts')]
    public function testMatchesWholeWordsAndThePartsOfANameInAnyCase(array $expected, string $text): void
    {
        self::assertSame($expected, self::wordsIn($text, ['invoice', 'cash-flow', 'mail_address']));
    }

    /**
     * @return iterable<string, array{list<string>, string}>
     */
    public static function texts(): iterable
    {
        yield 'a word' => [['invoice'], 'The Invoice is sent.'];
        yield 'a part of a snake_case name' => [['invoice'], 'invoice_send:'];
        yield 'a part of a key' => [['invoice'], 'nav.item.invoice'];
        yield 'a part of a longer word' => [[], 'invoiced invoices reinvoice'];
        yield 'a part of a longer word of another alphabet' => [[], 'éinvoice invoiceř'];
        yield 'another separator' => [['cash-flow', 'mail_address'], 'cash_flow, CashFlow, mail-address'];
    }

    /**
     * The words of each module that is not of the core, and its id.
     *
     * @return array<string, string>
     */
    private function words(ModuleGraph $graph): array
    {
        $words = [];
        foreach ($graph->all() as $module) {
            if (ModuleKind::Module !== $module->kind) {
                continue;
            }
            $directory = InstalledModules::directoryOf($module);
            foreach ([$module->id->value, ...$module->scopes, ...$this->toolStems($module, $directory), ...$this->schemaNames($directory)] as $word) {
                $words[strtolower((string) $word)] ??= $module->id->value;
            }
        }

        return $words;
    }

    /**
     * The names of the module's MCP tools without the prefix and the verb, "invoice" of "foresi_get_invoice".
     *
     * @return list<string>
     */
    private function toolStems(ModuleManifest $module, string $directory): array
    {
        $stems = [];
        foreach ($this->files($directory, ['php']) as $file) {
            preg_match_all("/'".preg_quote($module->toolPrefix(), '/')."[a-z]+_([a-z_]+)'/", (string) file_get_contents($file), $matches);
            $stems = [...$stems, ...$matches[1]];
        }

        return array_values(array_unique($stems));
    }

    /**
     * @return list<string>
     */
    private function schemaNames(string $directory): array
    {
        $file = $directory.'/config/api/schemas.yaml';
        if (!is_file($file)) {
            return [];
        }
        /** @var array{components?: array{schemas?: array<string, mixed>}} $schemas */
        $schemas = Yaml::parseFile($file);

        return array_keys($schemas['components']['schemas'] ?? []);
    }

    /**
     * The files of the installed modules of the core, by their name under src/.
     *
     * @return array<string, string>
     */
    private function coreFiles(ModuleGraph $graph): array
    {
        $files = [];
        foreach ($graph->all() as $module) {
            if (ModuleKind::Module === $module->kind) {
                continue;
            }
            $directory = InstalledModules::directoryOf($module);
            foreach ($this->files($directory, self::EXTENSIONS) as $file) {
                $name = substr($file, \strlen($directory) + 1);
                if (!str_starts_with($name, 'migrations/')) {
                    $files[$module->id->directory().'/'.$name] = $file;
                }
            }
        }
        ksort($files);

        return $files;
    }

    /**
     * @param list<string> $extensions
     *
     * @return list<string>
     */
    private function files(string $directory, array $extensions): array
    {
        $files = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file instanceof \SplFileInfo && \in_array($file->getExtension(), $extensions, true)) {
                $files[] = $file->getPathname();
            }
        }

        return $files;
    }

    private static function withoutComments(string $file): string
    {
        $text = (string) file_get_contents($file);

        return match (pathinfo($file, \PATHINFO_EXTENSION)) {
            'php' => implode('', array_map(static fn (\PhpToken $token): string => $token->is([\T_COMMENT, \T_DOC_COMMENT]) ? ' ' : $token->text, \PhpToken::tokenize($text))),
            'twig' => (string) preg_replace('/\{#.*?#\}/s', ' ', $text),
            'yaml' => (string) preg_replace('/(^|\s)#.*$/m', ' ', $text),
            default => (string) preg_replace(['~/\*.*?\*/~s', '~(^|\s)//.*$~m'], ' ', $text),
        };
    }

    /**
     * @param list<string> $words
     *
     * @return list<string> those the text holds
     */
    private static function wordsIn(string $text, array $words): array
    {
        return array_values(array_filter($words, static fn (string $word): bool => 1 === preg_match('/(?<![\p{L}\p{N}])'.preg_replace('/[-_]/', '[-_ ]?', $word).'(?![\p{L}\p{N}])/iu', $text)));
    }

    /**
     * @param array{words: list<string>, in: list<string>, reason: string} $entry
     */
    private static function allows(array $entry, string $word, string $name): bool
    {
        return \in_array($word, $entry['words'], true) && array_any($entry['in'], static fn (string $glob): bool => fnmatch($glob, $name));
    }

    /**
     * Whether the directory a glob starts in is installed; "Identity/Integration/Ui" is not without Ui.
     */
    private function installed(string $glob): bool
    {
        [$directory] = explode('/', $glob);
        foreach ($this->graph()->all() as $module) {
            if ($module->id->directory() === $directory) {
                $path = substr(strtok($glob, '*') ?: '', \strlen($directory));

                return file_exists(InstalledModules::directoryOf($module).$path);
            }
        }

        return false;
    }

    /**
     * @return list<array{words: list<string>, in: list<string>, reason: string}>
     */
    private function allowed(): array
    {
        /** @var list<array{words: list<string>, in: list<string>, reason: string}> $entries */
        $entries = Yaml::parseFile(self::ALLOWED);

        return $entries;
    }

    private function graph(): ModuleGraph
    {
        return new InstalledModules(\dirname(__DIR__, 4))->graph();
    }
}
