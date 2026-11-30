<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Idoklad\Application\View;

use Foresi\Idoklad\Domain\IdokladJobState;
use Foresi\Idoklad\Domain\ImportMode;
use Foresi\Shared\Application\View\DefaultView;
use Foresi\Shared\Application\View\Field;
use Foresi\Shared\Application\View\FieldType;
use Foresi\Shared\Application\View\ListDefinition;
use Foresi\Shared\Application\View\ListDefinitionSource;
use Foresi\Shared\Application\View\ListFields;

/**
 * The history of the move from iDoklad as a list with views (docs/design/list-pages.md, rule 8):
 * the pulls, the checks and the runs. Its one shipped view is All, the latest first.
 */
final class IdokladHistoryLists implements ListDefinitionSource
{
    public const string KEY = 'idoklad.history';
    public const string WHEN = 'when';
    public const string WHAT = 'what';
    public const string RECORDS = 'records';
    public const string STATE = 'state';
    /** A pull of the whole account and one of its changes. */
    public const string PULL = 'full';
    public const string CHANGES = 'changes';
    /** The state of a run taken back. */
    public const string UNDONE = 'undone';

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
        $kinds = [self::PULL => 'idoklad.pull.kind_full', self::CHANGES => 'idoklad.pull.kind_changes'];
        foreach (ImportMode::cases() as $mode) {
            $kinds[$mode->value] = 'idoklad.run.mode.'.$mode->value;
        }
        $states = [];
        foreach ([IdokladJobState::Running, IdokladJobState::Done, IdokladJobState::Failed] as $state) {
            $states[$state->value] = 'idoklad.job.state.'.$state->value;
        }
        $states[self::UNDONE] = 'idoklad.run.undone';

        return $this->list[$this->fields->audience()] ??= new ListDefinition(self::KEY, $this->fields->of(self::KEY, [
            new Field(self::WHEN, FieldType::Date, 'idoklad.history.column.when'),
            new Field(self::WHAT, FieldType::Enum, 'idoklad.history.column.what', options: array_keys($kinds), optionLabels: $kinds),
            new Field(self::RECORDS, FieldType::Number, 'idoklad.history.column.records'),
            new Field(self::STATE, FieldType::Enum, 'idoklad.history.column.state', options: array_keys($states), optionLabels: $states),
        ]), [new DefaultView(ListDefinition::ALL, 'idoklad.list.all', showCount: false, position: 0)]);
    }
}
