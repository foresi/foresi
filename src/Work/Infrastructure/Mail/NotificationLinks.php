<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Work\Infrastructure\Mail;

use Foresi\Identity\Contract\MembershipRef;
use Foresi\Shared\Infrastructure\Http\ScreenUrls;
use Foresi\Work\Contract\WorkScreens;
use Symfony\Component\HttpFoundation\UriSigner;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * The absolute links of a notification e-mail. The link that stops a kind of
 * e-mail names the person and the kind, and is signed with the secret of the
 * installation, so it works without signing in and cannot be changed to stop
 * someone else's. It does not expire, as an old e-mail should still stop the
 * next ones. An instance without screens has none of the links (plan 36.4).
 */
final readonly class NotificationLinks
{
    public function __construct(private ScreenUrls $urls, private UriSigner $signer)
    {
    }

    public function task(string $taskId): ?string
    {
        return $this->urls->of(WorkScreens::TASK, ['id' => $taskId], UrlGeneratorInterface::ABSOLUTE_URL);
    }

    public function inbox(): ?string
    {
        return $this->urls->of(WorkScreens::NOTIFICATIONS, [], UrlGeneratorInterface::ABSOLUTE_URL);
    }

    public function settings(): ?string
    {
        return $this->urls->of(WorkScreens::NOTIFICATION_SETTINGS, [], UrlGeneratorInterface::ABSOLUTE_URL);
    }

    /**
     * @param string $what the value of a kind, or the digest
     */
    public function unsubscribe(MembershipRef $membership, string $what): ?string
    {
        $url = $this->urls->of(WorkScreens::UNSUBSCRIBE, [
            'membership' => $membership->id(),
            'what' => $what,
            'lang' => $membership->locale(),
        ], UrlGeneratorInterface::ABSOLUTE_URL);

        return null === $url ? null : $this->signer->sign($url);
    }
}
