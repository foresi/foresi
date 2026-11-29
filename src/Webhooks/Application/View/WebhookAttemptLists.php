<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Webhooks\Application\View;

use Foresi\Shared\Application\View\DefaultView;
use Foresi\Shared\Application\View\Field;
use Foresi\Shared\Application\View\FieldType;
use Foresi\Shared\Application\View\ListDefinition;
use Foresi\Shared\Application\View\ListDefinitionSource;
use Foresi\Shared\Application\View\ListFields;
use Foresi\Webhooks\Application\AttemptTrigger;

/**
 * The attempts of a webhook delivery in its dialog as a list with views (docs/design/list-pages.md,
 * rule 10): one list for every delivery, the delivery the context of its rows. Its one shipped view
 * is All, every attempt in the order they were made.
 */
final class WebhookAttemptLists implements ListDefinitionSource
{
    public const string KEY = 'webhooks.attempts';
    public const string TRIGGER = 'trigger';
    public const string ERROR = 'error';

    /** @var array<string, ListDefinition> by the audience of the fields (ListFields::audience()) */
    private array $list = [];

    public function __construct(private readonly ListFields $fields)
    {
    }

    public function lists(): iterable
    {
        yield $this->list();
    }

    public function list(): ListDefinition
    {
        $triggers = array_map(static fn (AttemptTrigger $trigger): string => $trigger->value, AttemptTrigger::cases());

        return $this->list[$this->fields->audience()] ??= new ListDefinition(self::KEY, $this->fields->of(self::KEY, [
            new Field(self::TRIGGER, FieldType::Enum, 'webhooks.attempt.column.trigger', options: $triggers, optionLabels: array_combine($triggers, array_map(static fn (string $trigger): string => 'webhooks.attempt.trigger.'.$trigger, $triggers))),
            new Field(self::ERROR, FieldType::Text, 'webhooks.attempt.column.error'),
        ]), [new DefaultView(ListDefinition::ALL, 'webhooks.tab.all', showCount: false, position: 0)]);
    }
}
