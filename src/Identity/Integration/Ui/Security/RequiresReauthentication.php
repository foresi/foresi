<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Identity\Integration\Ui\Security;

/**
 * Marks a page that changes how the person signs in or what can act as them:
 * it opens only within Reauthentication::WINDOW of their last confirmation
 * (GitHub sudo mode). The reason names why they are asked, in their words.
 */
#[\Attribute(\Attribute::TARGET_METHOD)]
final readonly class RequiresReauthentication
{
    public const string TWO_FACTOR = 'two_factor';
    public const string API_TOKEN = 'api_token';
    public const string EMAIL = 'email';
    public const string PASSKEY = 'passkey';
    public const string LINKED_ACCOUNT = 'linked_account';
    /** A person without a password sets their first one. */
    public const string PASSWORD = 'password';
    public const array REASONS = [self::TWO_FACTOR, self::API_TOKEN, self::EMAIL, self::PASSKEY, self::LINKED_ACCOUNT, self::PASSWORD];

    public function __construct(public string $reason)
    {
        if (!\in_array($reason, self::REASONS, true)) {
            throw new \InvalidArgumentException(\sprintf('Unknown reason "%s" to confirm it is the person.', $reason));
        }
    }
}
