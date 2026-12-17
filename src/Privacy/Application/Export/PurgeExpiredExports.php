<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Privacy\Application\Export;

use Foresi\Privacy\Application\PrivacyRequests;
use Foresi\Shared\Contract\UnitOfWork;

/**
 * Removes the exports kept for their seven days (ADR 0058): the file goes, and
 * the request has no export until one is generated again.
 */
final readonly class PurgeExpiredExports
{
    public function __construct(private PrivacyRequests $requests, private ExportStore $store, private UnitOfWork $unit)
    {
    }

    /**
     * @return int how many exports were removed
     */
    public function run(\DateTimeImmutable $now): int
    {
        $expired = $this->requests->exportsExpiredBy($now);
        foreach ($expired as $request) {
            $key = $request->exportFileKey();
            if (null !== $key) {
                $this->store->delete($key);
            }
        }
        $this->unit->run(static function () use ($expired): void {
            foreach ($expired as $request) {
                $request->exportExpired();
            }
        });

        return \count($expired);
    }
}
