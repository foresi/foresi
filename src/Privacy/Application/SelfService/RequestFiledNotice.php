<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Privacy\Application\SelfService;

use Foresi\Privacy\Domain\PrivacyRequest;

/**
 * Tells the owners that a person filed a request from their profile, so that
 * it is answered by its due day.
 */
interface RequestFiledNotice
{
    /**
     * Never fails the filing: without a way to tell the owners, the request
     * still shows in Settings → Privacy.
     */
    public function filed(PrivacyRequest $request): void;
}
