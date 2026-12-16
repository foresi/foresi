<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Privacy\Infrastructure\File;

use Foresi\Privacy\Application\Erasure\Ledger\ErasureLedger;
use Foresi\Privacy\Application\Erasure\Ledger\LedgerLine;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The erasure ledger as a file of JSON lines in the share directory, which
 * the nightly backup carries (ADR 0064). Each line is written whole under an
 * exclusive lock and synced to disk before the call returns.
 */
final readonly class JsonlErasureLedger implements ErasureLedger
{
    public function __construct(
        #[Autowire(param: 'app.privacy_erasure_ledger')]
        private string $path,
    ) {
    }

    public function append(LedgerLine $line): void
    {
        $directory = \dirname($this->path);
        if (!is_dir($directory) && !@mkdir($directory, 0o770, true) && !is_dir($directory)) {
            throw new \RuntimeException(\sprintf('The directory of the erasure ledger %s could not be created.', $directory));
        }
        $file = @fopen($this->path, 'a');
        if (false === $file) {
            throw new \RuntimeException(\sprintf('The erasure ledger %s could not be opened.', $this->path));
        }
        try {
            $text = $line->toJson()."\n";
            if (!flock($file, \LOCK_EX) || \strlen($text) !== fwrite($file, $text) || !fflush($file) || !fsync($file)) {
                throw new \RuntimeException(\sprintf('The line %s could not be written to the erasure ledger %s.', $line->id, $this->path));
            }
        } finally {
            flock($file, \LOCK_UN);
            fclose($file);
        }
    }

    public function lines(): iterable
    {
        if (!is_file($this->path)) {
            return;
        }
        $file = @fopen($this->path, 'r');
        if (false === $file) {
            throw new \RuntimeException(\sprintf('The erasure ledger %s could not be read.', $this->path));
        }
        try {
            flock($file, \LOCK_SH);
            $number = 0;
            while (false !== ($text = fgets($file))) {
                ++$number;
                if ('' === trim($text)) {
                    continue;
                }
                try {
                    yield LedgerLine::fromJson($text);
                } catch (\UnexpectedValueException $invalid) {
                    throw new \RuntimeException(\sprintf('Line %d of the erasure ledger %s is not valid: %s', $number, $this->path, $invalid->getMessage()), 0, $invalid);
                }
            }
        } finally {
            flock($file, \LOCK_UN);
            fclose($file);
        }
    }
}
