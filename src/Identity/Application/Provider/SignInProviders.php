<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Identity\Application\Provider;

use Foresi\Identity\Domain\SignInProvider;

/**
 * The sign-in providers an owner set up (ADR 0060).
 */
interface SignInProviders
{
    /**
     * @return list<SignInProvider> in the order they were added
     */
    public function all(): array;

    public function get(string $id): ?SignInProvider;

    public function byIssuer(string $issuer): ?SignInProvider;

    public function save(SignInProvider $provider): void;

    public function remove(SignInProvider $provider): void;
}
