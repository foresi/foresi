<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Webhooks\Infrastructure\Column;

use Foresi\Shared\Domain\View\AttributeType;
use Foresi\Ui\Contract\Attribute;
use Foresi\Ui\Contract\DataSource;
use Foresi\Webhooks\Application\Query\AttemptRow;
use Foresi\Webhooks\Application\View\WebhookAttemptLists;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The columns of the attempts of a delivery, those its dialog always showed: when, what started
 * it, the status the receiver answered with, how long it took and a short error.
 */
final readonly class WebhookAttemptColumns implements DataSource
{
    public const string LIST = WebhookAttemptLists::KEY;

    public function __construct(private TranslatorInterface $translator)
    {
    }

    public function attributes(string $list): iterable
    {
        if (self::LIST !== $list) {
            return [];
        }
        $at = fn (AttemptRow $attempt): string => $attempt->attemptedAt->format($this->translator->trans('format.datetime'));
        $trigger = fn (AttemptRow $attempt): string => $this->translator->trans('webhooks.attempt.trigger.'.$attempt->trigger);
        $duration = fn (AttemptRow $attempt): string => $this->translator->trans('webhooks.attempt.duration', ['ms' => $attempt->durationMs]);

        return [
            new Attribute('at', 'webhooks.attempt.column.at', AttributeType::Text, $at, defaultVisible: true, defaultPosition: 10, cell: $at, locked: true),
            new Attribute('trigger', 'webhooks.attempt.column.trigger', AttributeType::Text, $trigger, defaultVisible: true, defaultPosition: 20, cell: $trigger, phone: false),
            new Attribute('code', 'webhooks.delivery.column.code', AttributeType::Number, static fn (AttemptRow $attempt): ?int => $attempt->statusCode, defaultVisible: true, defaultPosition: 30, cell: fn (AttemptRow $attempt): array|string => null === $attempt->statusCode ? ['empty' => $this->translator->trans('webhooks.none.response')] : (string) $attempt->statusCode),
            new Attribute('duration', 'webhooks.attempt.column.duration', AttributeType::Number, static fn (AttemptRow $attempt): int => $attempt->durationMs, defaultVisible: true, defaultPosition: 40, cell: $duration, phone: false),
            new Attribute('error', 'webhooks.attempt.column.error', AttributeType::Text, static fn (AttemptRow $attempt): ?string => $attempt->error, defaultVisible: true, defaultPosition: 50, cell: fn (AttemptRow $attempt): array|string => $attempt->error ?? ['empty' => $this->translator->trans('webhooks.none.error')], truncate: true),
        ];
    }
}
