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
use Foresi\Webhooks\Application\Query\DeliveryRow;

/**
 * The deliveries of a webhook endpoint on its page as a list with views (docs/design/list-pages.md,
 * rule 10): one list for every endpoint, the endpoint the context of its rows. Its one shipped view
 * is All, every delivery newest first.
 */
final class WebhookDeliveryLists implements ListDefinitionSource
{
    public const string KEY = 'webhooks.deliveries';
    public const string EVENT = 'event';
    public const string STATUS = 'status';
    public const string PING = 'ping';
    public const array STATUSES = [DeliveryRow::PENDING, DeliveryRow::SUCCEEDED, DeliveryRow::FAILED];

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
        $statuses = self::STATUSES;

        return $this->list[$this->fields->audience()] ??= new ListDefinition(self::KEY, $this->fields->of(self::KEY, [
            new Field(self::EVENT, FieldType::Text, 'webhooks.delivery.column.event'),
            new Field(self::STATUS, FieldType::Enum, 'webhooks.column.status', options: $statuses, optionLabels: array_combine($statuses, array_map(static fn (string $status): string => 'webhooks.delivery.status.'.$status, $statuses))),
            new Field(self::PING, FieldType::Boolean, 'webhooks.delivery.ping'),
        ]), [new DefaultView(ListDefinition::ALL, 'webhooks.tab.all', showCount: false, position: 0)]);
    }
}
