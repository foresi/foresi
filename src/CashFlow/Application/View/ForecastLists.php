<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\CashFlow\Application\View;

use Foresi\CashFlow\Application\CashFlowStore;
use Foresi\CashFlow\Contract\FlowCertainty;
use Foresi\CashFlow\Domain\Scenario;
use Foresi\Shared\Application\View\Condition;
use Foresi\Shared\Application\View\DefaultView;
use Foresi\Shared\Application\View\Field;
use Foresi\Shared\Application\View\FieldType;
use Foresi\Shared\Application\View\ListDefinition;
use Foresi\Shared\Application\View\ListDefinitionSource;
use Foresi\Shared\Application\View\ListFields;
use Foresi\Shared\Application\View\ViewFilter;

/**
 * The cash flow forecast as a list with views (docs/design/list-pages.md, rule 11). Its fields decide
 * what is forecast: how sure a flow is, and whether the periods are twelve months, as All shows
 * them, or thirteen weeks, as its other shipped view (Float's weekly or monthly toggle).
 */
final class ForecastLists implements ListDefinitionSource
{
    public const string KEY = 'cash_flow.forecast';
    public const string CERTAINTY = 'certainty';
    public const string SCENARIO = 'scenario';
    public const string PERIOD = 'period';
    public const string MONTHS = 'months';
    public const string WEEKS = 'weeks';

    /** @var array<string, ListDefinition> by the audience of the fields (ListFields::audience()) */
    private array $list = [];

    public function __construct(private readonly ListFields $fields, private readonly CashFlowStore $store)
    {
    }

    public function lists(): iterable
    {
        yield $this->list();
    }

    public function list(): ListDefinition
    {
        $certainties = FlowCertainty::values();
        $fields = [
            new Field(self::CERTAINTY, FieldType::Enum, 'cash_flow.filter.certainty', options: $certainties, optionLabels: array_combine($certainties, array_map(static fn (string $certainty): string => 'cash_flow.certainty.'.$certainty, $certainties))),
            new Field(self::PERIOD, FieldType::Enum, 'cash_flow.filter.period', options: [self::MONTHS, self::WEEKS], optionLabels: [self::MONTHS => 'cash_flow.filter.months', self::WEEKS => 'cash_flow.filter.weeks']),
        ];
        // The scenarios shown (ADR 0055), by the names people gave them, the unnamed main plan by its translation
        // key, as the filter translates its labels; only once there is a choice.
        $scenarios = $this->store->scenarios();
        if (\count($scenarios) > 1) {
            $ids = array_map(static fn (Scenario $scenario): string => $scenario->id(), $scenarios);
            $fields[] = new Field(self::SCENARIO, FieldType::Enum, 'cash_flow.filter.scenario', ['is', 'is_any_of'], options: $ids, optionLabels: array_combine($ids, array_map(static fn (Scenario $scenario): string => $scenario->name() ?? 'cash_flow.scenario.default_name', $scenarios)));
        }

        return $this->list[$this->fields->audience()] ??= new ListDefinition(self::KEY, $this->fields->of(self::KEY, $fields), [
            new DefaultView(ListDefinition::ALL, 'cash_flow.view.months', showCount: false, position: 0),
            new DefaultView(self::WEEKS, 'cash_flow.view.weeks', new ViewFilter([new Condition(self::PERIOD, 'is', self::WEEKS)]), showCount: false, position: 1),
        ], \count($scenarios) > 1 ? [self::CERTAINTY, self::SCENARIO] : [self::CERTAINTY]);
    }

    /**
     * The ids of the scenarios a filter shows; null without a condition, when every scenario is shown.
     *
     * @return list<string>|null
     */
    public static function scenarios(ViewFilter $filter): ?array
    {
        $named = [];
        foreach ($filter->on(self::SCENARIO) as $condition) {
            array_push($named, ...array_filter(\is_array($condition->value) ? $condition->value : [$condition->value], \is_string(...)));
        }

        return [] === $filter->on(self::SCENARIO) ? null : array_values(array_unique($named));
    }

    /**
     * The certainties a filter keeps; null without a condition, when every flow counts.
     *
     * @return list<FlowCertainty>|null
     */
    public static function certainties(ViewFilter $filter): ?array
    {
        $kept = self::kept($filter, self::CERTAINTY, FlowCertainty::values());

        return null === $kept ? null : array_values(array_filter(array_map(FlowCertainty::tryFrom(...), $kept)));
    }

    /**
     * The periods a filter shows: thirteen weeks when it leaves nothing but them, else twelve months.
     *
     * @return self::MONTHS|self::WEEKS
     */
    public static function periods(ViewFilter $filter): string
    {
        return [self::WEEKS] === self::kept($filter, self::PERIOD, [self::MONTHS, self::WEEKS]) ? self::WEEKS : self::MONTHS;
    }

    /**
     * The values of a field its conditions keep: each narrows them, "is" and "is any of" to its values,
     * "is not" and "is none of" to the others; null without a condition.
     *
     * @param list<string> $values
     *
     * @return list<string>|null
     */
    private static function kept(ViewFilter $filter, string $field, array $values): ?array
    {
        $conditions = $filter->on($field);
        foreach ($conditions as $condition) {
            $named = array_filter(\is_array($condition->value) ? $condition->value : [$condition->value], \is_string(...));
            $values = \in_array($condition->op, ['is_not', 'is_none_of'], true) ? array_diff($values, $named) : array_intersect($values, $named);
        }

        return [] === $conditions ? null : array_values($values);
    }
}
