<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Catalog\Infrastructure\Screen;

use Foresi\Audit\Application\HistoryStep;
use Foresi\Audit\Application\RecordHistory;
use Foresi\Catalog\Application\ProductTags;
use Foresi\Catalog\Domain\Product;
use Foresi\Identity\Application\UserRepository;
use Foresi\Instance\Application\InstanceClock;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The history of a product as the items of a Ui:Timeline: who created, changed,
 * archived or restored it, and the fields changed by their labels, the custom ones
 * the person sees among them. For a product the caller let the person open.
 */
final readonly class ProductHistory
{
    private const array FIELDS = [
        'name' => 'catalog.product.field.name',
        'description' => 'catalog.product.field.description',
        'unit' => 'catalog.product.field.unit',
        'unitPriceMinor' => 'catalog.product.field.unit_price',
        'currency' => 'catalog.product.field.currency',
        'billingKind' => 'catalog.product.field.billing_kind',
        'recurrenceUnit' => 'catalog.product.field.recurrence_unit',
        'interval' => 'catalog.product.field.recurrence_unit',
        'cycles' => 'catalog.history.cycles',
    ];

    public function __construct(
        private RecordHistory $history,
        private UserRepository $users,
        private InstanceClock $clock,
        private TranslatorInterface $translator,
        private ?ProductTags $tags = null,
    ) {
    }

    /**
     * @return list<array{time: string, datetime: string, icon: string, text: string}> newest first
     */
    public function of(Product $product): array
    {
        $steps = $this->history->of(Product::class, $product->id(), self::FIELDS, static fn (array $changes): ?string => match (true) {
            !\array_key_exists('archivedAt', $changes) => null,
            null === $changes['archivedAt'][1] => 'restored',
            default => 'archived',
        }, fn (string $class, array $changes): ?array => $this->tags?->historyChange($class, $changes));
        $names = $this->users->namesOf(array_values(array_unique(array_filter(array_map(static fn (HistoryStep $step): ?string => $step->userId, $steps), \is_string(...)))));

        return array_map(fn (HistoryStep $step): array => $this->item($step, $names), $steps);
    }

    /**
     * @param array<string, string> $names by user id
     *
     * @return array{time: string, datetime: string, icon: string, text: string}
     */
    private function item(HistoryStep $step, array $names): array
    {
        $parts = null === $step->event ? [] : [$this->translator->trans('catalog.history.event.'.$step->event)];
        if ([] !== $step->fields) {
            $parts[] = $this->translator->trans('catalog.history.fields', ['fields' => implode(', ', array_map($this->translator->trans(...), $step->fields))]);
        }
        foreach (['tags_added' => $step->added, 'tags_removed' => $step->removed] as $key => $tags) {
            if ([] !== $tags) {
                $parts[] = $this->translator->trans('catalog.history.'.$key, ['count' => \count($tags), 'names' => implode(', ', $tags)]);
            }
        }
        $at = $step->at->setTimezone($this->clock->timezone());

        return [
            'time' => $at->format($this->translator->trans('format.datetime')),
            'datetime' => $at->format(\DATE_ATOM),
            'icon' => match ($step->event) {
                HistoryStep::CREATED => 'plus',
                'archived' => 'archive',
                'restored' => 'archive-restore',
                default => 'pencil',
            },
            'text' => $this->translator->trans('catalog.history.entry', [
                'who' => $names[$step->userId ?? ''] ?? $this->translator->trans('catalog.history.system'),
                'what' => implode('; ', $parts),
            ]),
        ];
    }
}
