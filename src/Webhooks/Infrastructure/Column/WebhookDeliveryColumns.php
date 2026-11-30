<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Webhooks\Infrastructure\Column;

use Foresi\Shared\Domain\View\AttributeType;
use Foresi\Ui\Contract\Attribute;
use Foresi\Ui\Contract\DataSource;
use Foresi\Webhooks\Application\Query\DeliveryRow;
use Foresi\Webhooks\Application\View\WebhookDeliveryLists;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The columns of the deliveries of an endpoint, those its page always showed: the event, the
 * status, the attempts, the last status code, when it was made, and the next attempt or when it
 * finished.
 */
final readonly class WebhookDeliveryColumns implements DataSource
{
    public const string LIST = WebhookDeliveryLists::KEY;

    public function __construct(private TranslatorInterface $translator)
    {
    }

    public function attributes(string $list): iterable
    {
        if (self::LIST !== $list) {
            return [];
        }
        $event = fn (DeliveryRow $row): string => $row->isPing() ? $this->translator->trans('webhooks.delivery.ping') : $row->eventType;
        $status = fn (DeliveryRow $row): string => $this->translator->trans('webhooks.delivery.status.'.$row->status);
        $tone = static fn (DeliveryRow $row): string => match ($row->status) {
            DeliveryRow::SUCCEEDED => 'green',
            DeliveryRow::FAILED => 'red',
            default => 'amber',
        };
        $code = static fn (DeliveryRow $row): string => null === $row->lastStatusCode ? '' : (string) $row->lastStatusCode;
        $created = fn (DeliveryRow $row): string => $this->dateTime($row->createdAt);
        $next = fn (DeliveryRow $row): string => ($at = $row->isPending() ? $row->nextAttemptAt : $row->finishedAt) instanceof \DateTimeImmutable ? $this->dateTime($at) : '';

        return [
            new Attribute('event', 'webhooks.delivery.column.event', AttributeType::Text, $event, defaultVisible: true, defaultPosition: 10, cell: $event, locked: true, truncate: true),
            new Attribute('status', 'webhooks.column.status', AttributeType::Text, $status, defaultVisible: true, defaultPosition: 20, cell: static fn (DeliveryRow $row): array => ['badges' => [['label' => $status($row), 'tone' => $tone($row)]]]),
            new Attribute('attempts', 'webhooks.delivery.column.attempts', AttributeType::Number, static fn (DeliveryRow $row): int => $row->attempts, defaultVisible: true, defaultPosition: 30, cell: static fn (DeliveryRow $row): string => (string) $row->attempts, phone: false),
            new Attribute('code', 'webhooks.delivery.column.code', AttributeType::Number, static fn (DeliveryRow $row): ?int => $row->lastStatusCode, defaultVisible: true, defaultPosition: 40, cell: fn (DeliveryRow $row): array|string => '' === $code($row) ? ['empty' => $this->translator->trans('webhooks.none.response')] : $code($row), phone: false),
            new Attribute('created', 'webhooks.column.created', AttributeType::Text, $created, defaultVisible: true, defaultPosition: 50, cell: $created),
            new Attribute('next', 'webhooks.delivery.column.next', AttributeType::Text, $next, defaultVisible: true, defaultPosition: 60, cell: fn (DeliveryRow $row): array|string => '' === $next($row) ? ['empty' => $this->translator->trans('webhooks.none.retry')] : $next($row), phone: false),
        ];
    }

    private function dateTime(\DateTimeImmutable $at): string
    {
        return $at->format($this->translator->trans('format.datetime'));
    }
}
