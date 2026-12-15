<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Deals\Integration\Tags;

use Foresi\Deals\Application\SalesAccess;
use Foresi\Deals\Application\SalesClock;
use Foresi\Deals\Application\SalesStore;
use Foresi\Deals\Contract\Event\DealUpdated;
use Foresi\Deals\Contract\SalesRecords;
use Foresi\Deals\Domain\Deal;
use Foresi\Deals\Infrastructure\Controller\DealController;
use Foresi\Shared\Contract\Event\EventRecorder;
use Foresi\Shared\Domain\Id;
use Foresi\Tags\Contract\TagAuditRoot;
use Foresi\Tags\Contract\TagTarget;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * The deals carry the firm's tags (spec 36.18): the owners and members of the
 * firm, who work with its deals, see them, a deal's in the trash too, and change
 * them on a deal out of the trash, as they change the deal itself. Each change is
 * in the deal's history, marks the deal changed and names the field "tags" in its
 * deals.deal.updated.
 */
final readonly class DealTagTarget implements TagTarget
{
    public const string KIND = SalesRecords::KIND;

    public function __construct(
        private SalesAccess $access,
        private SalesStore $store,
        private EventRecorder $events,
        private SalesClock $clock,
        private UrlGeneratorInterface $urls,
    ) {
    }

    public function kinds(): array
    {
        return [self::KIND];
    }

    public function kindLabel(string $kind): string
    {
        return 'deals.deals.title';
    }

    public function canSee(string $kind, string $id): bool
    {
        return $this->access->mayWork() && $this->deal($kind, $id) instanceof Deal;
    }

    public function canTag(string $kind, string $id): bool
    {
        return $this->access->mayWork() && false === $this->deal($kind, $id)?->isTrashed();
    }

    public function label(string $kind, string $id): ?string
    {
        return $this->deal($kind, $id)?->title();
    }

    public function url(string $kind, string $id): ?string
    {
        return $this->deal($kind, $id) instanceof Deal ? $this->urls->generate(DealController::DEAL_ROUTE, ['id' => $id]) : null;
    }

    public function auditRoot(string $kind, string $id): ?TagAuditRoot
    {
        return self::KIND === $kind ? new TagAuditRoot(Deal::class, $id) : null;
    }

    public function tagsChanged(string $kind, string $id): void
    {
        // A merge of tags reaches the deals in the trash too.
        $deal = $this->deal($kind, $id);
        if ($deal instanceof Deal) {
            $deal->touch($this->clock->now());
            $this->events->record(new DealUpdated($deal->id(), $deal->status()->value, $deal->stageId(), changed: [DealUpdated::TAGS]));
        }
    }

    private function deal(string $kind, string $id): ?Deal
    {
        return self::KIND === $kind && Id::isValid($id) ? $this->store->deal($id) : null;
    }
}
