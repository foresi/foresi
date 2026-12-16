<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Privacy\Fixtures;

use Foresi\Privacy\Application\Erasure\Ledger\ErasureLedger;
use Foresi\Privacy\Application\Erasure\Ledger\LedgerLine;

/**
 * The erasure ledger of the tests, one per kernel, kept as the file would
 * keep it: each line as its JSON. failing makes the next append fail.
 */
final class InMemoryErasureLedger implements ErasureLedger
{
    /** @var list<string> */
    public array $json = [];
    public bool $failing = false;

    public function append(LedgerLine $line): void
    {
        if ($this->failing) {
            throw new \RuntimeException('The disk is full.');
        }
        $this->json[] = $line->toJson();
    }

    public function lines(): iterable
    {
        foreach ($this->json as $json) {
            yield LedgerLine::fromJson($json);
        }
    }
}
