<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Deals\Integration\Meetings;

use Foresi\Deals\Application\DealReads;
use Foresi\Deals\Application\SalesRefused;
use Foresi\Deals\Contract\SalesRecords;
use Foresi\Deals\Domain\Deal;
use Foresi\Deals\Infrastructure\Controller\DealController;
use Foresi\Meetings\Contract\MeetingTarget;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Meetings about a deal, such as the client's meetings before an offer: the deal
 * is seen by the owners and members, who see the deals. A deal in the trash
 * counts as gone: the meeting keeps the link and shows nothing of it.
 */
final readonly class DealMeetingTarget implements MeetingTarget
{
    public function __construct(private DealReads $reads, private UrlGeneratorInterface $urls)
    {
    }

    public function kinds(): array
    {
        return [SalesRecords::KIND];
    }

    public function canSee(string $kind, string $id): bool
    {
        return $this->deal($kind, $id) instanceof Deal;
    }

    public function canLink(string $kind, string $id): bool
    {
        return $this->canSee($kind, $id);
    }

    public function label(string $kind, string $id): ?string
    {
        return $this->deal($kind, $id)?->title();
    }

    public function url(string $kind, string $id): ?string
    {
        $deal = $this->deal($kind, $id);

        return $deal instanceof Deal ? $this->urls->generate(DealController::DEAL_ROUTE, ['id' => $deal->id()]) : null;
    }

    private function deal(string $kind, string $id): ?Deal
    {
        if (SalesRecords::KIND !== $kind || !Uuid::isValid($id)) {
            return null;
        }
        try {
            $deal = $this->reads->deal($id)->deal;
        } catch (SalesRefused) {
            // Not found, or a guest, who sees no deal.
            return null;
        }

        return $deal->isTrashed() ? null : $deal;
    }
}
