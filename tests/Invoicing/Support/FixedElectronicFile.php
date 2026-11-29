<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Invoicing\Support;

use Foresi\Invoicing\Contract\ElectronicFile;
use Foresi\Invoicing\Contract\IssuedDocument;
use Foresi\Invoicing\Contract\Output\ElectronicFileFormat;

/**
 * An electronic file format of a test: a small XML naming the format and the
 * document's number, or none. It counts how often it was asked.
 */
final class FixedElectronicFile implements ElectronicFileFormat
{
    public int $asked = 0;

    public function __construct(private readonly string $key, private readonly string $extension = 'xml', private readonly bool $applies = true, private readonly bool $embed = true)
    {
    }

    public function key(): string
    {
        return $this->key;
    }

    public function for(IssuedDocument $document): ?ElectronicFile
    {
        ++$this->asked;

        return $this->applies ? new ElectronicFile($this->key.'.'.$this->extension, '<'.$this->key.'>'.$document->number.'</'.$this->key.'>', 'text/xml', $this->key, $this->extension, $this->embed) : null;
    }
}
