<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Deals\Infrastructure\Screen;

use Foresi\Audit\Application\HistoryStep;
use Foresi\Audit\Application\RecordHistory;
use Foresi\Deals\Application\DealTags;
use Foresi\Deals\Domain\Deal;
use Foresi\Deals\Domain\DealStatus;
use Foresi\Identity\Application\UserRepository;
use Foresi\Instance\Application\InstanceClock;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The history of a deal as the items of a Ui:Timeline: who created, changed, won,
 * lost, reopened, trashed or restored it, the fields changed by their labels,
 * the custom ones the person sees among them, and the tags added and removed by
 * their names. For a deal the caller let the person open.
 */
final readonly class DealHistory
{
    /** The fields told by their label; what closing and trashing set besides is told by the event. */
    private const array FIELDS = [
        'title' => 'deals.deal.field.title',
        'description' => 'deals.deal.field.description',
        'clientPartyId' => 'deals.deal.field.client',
        'ownerUserId' => 'deals.deal.field.owner',
        'stageId' => 'deals.deal.field.stage',
    ];

    public function __construct(
        private RecordHistory $history,
        private UserRepository $users,
        private InstanceClock $clock,
        private TranslatorInterface $translator,
        private ?DealTags $tags = null,
    ) {
    }

    /**
     * @return list<array{time: string, datetime: string, icon: string, text: string}> newest first
     */
    public function of(Deal $deal): array
    {
        $steps = $this->history->of(Deal::class, $deal->id(), self::FIELDS, $this->event(...), fn (string $class, array $changes): ?array => $this->tags?->historyChange($class, $changes));
        $names = $this->users->namesOf(array_values(array_unique(array_filter(array_map(static fn (HistoryStep $step): ?string => $step->userId, $steps), \is_string(...)))));

        return array_map(fn (HistoryStep $step): array => $this->item($step, $names), $steps);
    }

    /**
     * @param array<string, array<mixed>> $changes
     */
    private function event(array $changes): ?string
    {
        if (\array_key_exists('trashedAt', $changes)) {
            return null === $changes['trashedAt'][1] ? 'restored' : 'trashed';
        }

        return match ($changes['status'][1] ?? null) {
            DealStatus::Won->value => 'won',
            DealStatus::Lost->value => 'lost',
            DealStatus::Open->value => 'reopened',
            default => null,
        };
    }

    /**
     * @param array<string, string> $names by user id
     *
     * @return array{time: string, datetime: string, icon: string, text: string}
     */
    private function item(HistoryStep $step, array $names): array
    {
        $parts = null === $step->event ? [] : [$this->translator->trans('deals.history.event.'.$step->event)];
        if ([] !== $step->fields) {
            $parts[] = $this->translator->trans('deals.history.fields', ['fields' => implode(', ', array_map($this->translator->trans(...), $step->fields))]);
        }
        foreach (['tags_added' => $step->added, 'tags_removed' => $step->removed] as $key => $tags) {
            if ([] !== $tags) {
                $parts[] = $this->translator->trans('deals.history.'.$key, ['count' => \count($tags), 'names' => implode(', ', $tags)]);
            }
        }
        $at = $step->at->setTimezone($this->clock->timezone());

        return [
            'time' => $at->format($this->translator->trans('format.datetime')),
            'datetime' => $at->format(\DATE_ATOM),
            'icon' => match ($step->event) {
                HistoryStep::CREATED => 'plus',
                'won' => 'circle-check',
                'lost' => 'x',
                'reopened' => 'refresh-cw',
                'trashed' => 'trash-2',
                'restored' => 'archive-restore',
                default => 'pencil',
            },
            'text' => $this->translator->trans('deals.history.entry', [
                'who' => $names[$step->userId ?? ''] ?? $this->translator->trans('deals.history.system'),
                'what' => implode('; ', $parts),
            ]),
        ];
    }
}
