<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\TaxesAndContributions\Application\View;

use Foresi\Shared\Application\View\DefaultView;
use Foresi\Shared\Application\View\Field;
use Foresi\Shared\Application\View\FieldType;
use Foresi\Shared\Application\View\ListDefinition;
use Foresi\Shared\Application\View\ListDefinitionSource;
use Foresi\Shared\Application\View\ListFields;
use Foresi\TaxesAndContributions\Contract\ForecastCertainty;

/**
 * The forecast part of the year end by its source as a list with views (docs/design/list-pages.md,
 * rule 11): one row a certainty. Its one shipped view is All.
 */
final class TaxForecastLists implements ListDefinitionSource
{
    public const string KEY = 'taxes.forecast';
    public const string CERTAINTY = 'certainty';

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
        $certainties = array_column(ForecastCertainty::cases(), 'value');

        return $this->list[$this->fields->audience()] ??= new ListDefinition(self::KEY, $this->fields->of(self::KEY, [
            new Field(self::CERTAINTY, FieldType::Enum, 'taxes.page.forecast.certainty_column', options: $certainties, optionLabels: array_combine($certainties, array_map(static fn (string $certainty): string => 'taxes.page.forecast.certainty.'.$certainty, $certainties))),
        ]), [new DefaultView(ListDefinition::ALL, 'taxes.list.all', showCount: false, position: 0)]);
    }
}
