<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tags\Infrastructure\Column;

use Foresi\Shared\Domain\View\AttributeType;
use Foresi\Tags\Application\TagSummary;
use Foresi\Tags\Application\TagTargets;
use Foresi\Tags\Application\View\TagLists;
use Foresi\Ui\Contract\Attribute;
use Foresi\Ui\Contract\DataSource;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The columns of Settings → Tags: the name, how the tag looks, how many records
 * of each kind carry it and when it was made; in the trash, who trashed it and
 * when instead of the preview, and the name as the tag looks.
 */
final readonly class TagColumns implements DataSource
{
    public const string LIST = TagLists::KEY;

    public function __construct(private TranslatorInterface $translator, private TagTargets $targets)
    {
    }

    public function attributes(string $list): iterable
    {
        if (self::LIST !== $list) {
            return [];
        }
        $trash = static fn (array $context): bool => true === ($context['trash'] ?? false);
        $notTrash = static fn (array $context): bool => true !== ($context['trash'] ?? false);
        $badge = static fn (TagSummary $tag): array => ['badges' => [['label' => $tag->name, 'tone' => $tag->colour->value]]];
        $date = fn (?\DateTimeImmutable $at): string => $at?->format($this->translator->trans('format.datetime')) ?? '';

        return [
            new Attribute('name', 'tags.column.name', AttributeType::Text, static fn (TagSummary $tag): string => $tag->name, defaultVisible: true, defaultPosition: 10, cell: static fn (TagSummary $tag): array|string => $tag->isTrashed() ? $badge($tag) : $tag->name, locked: true, truncate: true),
            new Attribute('preview', 'tags.column.preview', AttributeType::Text, static fn (TagSummary $tag): string => $tag->name, defaultVisible: true, defaultPosition: 20, cell: $badge, available: $notTrash),
            new Attribute('records', 'tags.column.records', AttributeType::Number, static fn (TagSummary $tag): int => $tag->total(), defaultVisible: true, defaultPosition: 30, cell: fn (TagSummary $tag): string => $this->records($tag)),
            new Attribute('created_at', 'tags.column.created_at', AttributeType::DateTime, static fn (TagSummary $tag): \DateTimeImmutable => $tag->createdAt, defaultVisible: false, defaultPosition: 40, cell: static fn (TagSummary $tag): string => $date($tag->createdAt), available: $notTrash),
            new Attribute('deleted_by', 'tags.column.deleted_by', AttributeType::Text, static fn (TagSummary $tag): string => $tag->deletedByName ?? '', defaultVisible: true, defaultPosition: 50, cell: static fn (TagSummary $tag): string => $tag->deletedByName ?? '', phone: false, truncate: true, available: $trash),
            new Attribute('deleted_at', 'tags.column.deleted_at', AttributeType::DateTime, static fn (TagSummary $tag): ?\DateTimeImmutable => $tag->deletedAt, defaultVisible: true, defaultPosition: 60, cell: static fn (TagSummary $tag): string => $date($tag->deletedAt), available: $trash),
        ];
    }

    /**
     * How many records carry the tag, by kind, such as "Tasks 3 · Vehicles 1"; 0 for none.
     */
    private function records(TagSummary $tag): string
    {
        if ([] === $tag->records) {
            return '0';
        }
        $kinds = $this->targets->kinds();
        $parts = [];
        foreach ($tag->records as $kind => $count) {
            $parts[] = $this->translator->trans($kinds[$kind] ?? $kind).' '.$count;
        }

        return implode(' · ', $parts);
    }
}
