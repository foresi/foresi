<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Ui\Column;

use Foresi\Shared\Application\ActorRole;
use Foresi\Shared\Application\View\ListView;
use Foresi\Shared\Application\View\SavedViews;
use Foresi\Shared\Application\View\SavedViewUserStates;
use Foresi\Shared\Application\View\ViewFilter;
use Foresi\Shared\Domain\View\Placement;
use Foresi\Ui\Column\RememberedDisplay;
use Foresi\Ui\Contract\ListDisplay;
use Foresi\Ui\Contract\WorkingDisplay;
use Foresi\Ui\Contract\WorkingState;
use PHPUnit\Framework\TestCase;

/**
 * A display the person last used on a view comes back as the address WorkingDisplay reads.
 */
final class RememberedDisplayTest extends TestCase
{
    public function testARememberedDisplayIsReadAsItsAddress(): void
    {
        $query = $this->queryOf(['columns' => [['key' => 'name'], 'not a column', ['key' => 'email', 'width' => 200]], 'density' => 'dense', 'group_by' => 'kind', 'pinned' => ['city', 7, 'kind']], ['q' => 'example']);

        self::assertSame(['cols' => 'name,email', 'widths' => 'email:200', 'hidden_cols' => '', 'group' => 'kind', 'pins' => 'city,kind', 'q' => 'example'], $query, 'A density stored before is left out.');
    }

    public function testWhatTheDisplayLeavesOutIsTheViewsOwn(): void
    {
        self::assertSame(['cols' => 'name,kind', 'widths' => '', 'hidden_cols' => ''], $this->queryOf(['columns' => [['key' => 'name'], ['key' => 'kind', 'width' => 0]], 'pinned' => 'not a list', 'group_by' => 7]), 'A width of no px is none.');
        self::assertSame(['cols' => '', 'widths' => '', 'hidden_cols' => '', 'pins' => ''], $this->queryOf(['pinned' => []]), 'A display that pins none pins none.');
    }

    public function testTheSettingsSheetsColumnsKeepTheWidthsDragged(): void
    {
        $remembered = ['columns' => [['key' => 'name', 'width' => 240], ['key' => 'email', 'width' => 180]]];

        self::assertSame(['cols' => 'name,kind', 'widths' => 'name:240,email:180'], $this->queryOf($remembered, ['cols' => 'name,kind'], named: true));
        self::assertSame(['widths' => ''], $this->queryOf($remembered, ['widths' => ''], named: true), 'Reset names the view\'s own widths, and forgets the rest too.');
    }

    public function testADraggedColumnKeepsTheColumnsHidden(): void
    {
        $remembered = ['columns' => [['key' => 'name', 'width' => 240], ['key' => 'email']], 'pinned' => ['city']];

        self::assertSame(['widths' => 'name:300', 'cols' => 'name,email', 'hidden_cols' => '', 'pins' => 'city'], $this->queryOf($remembered, ['widths' => 'name:300'], named: true));
    }

    public function testTheColumnsOfASeriesARememberedDisplayHidesAreNamedApartFromThoseItDoesNotKnow(): void
    {
        $remembered = ['columns' => [['key' => 'name'], ['key' => 'month_1', 'width' => 90], ['key' => 'month_2', 'hidden' => true], ['key' => 'month_3', 'hidden' => true]]];

        self::assertSame(['cols' => 'name,month_1', 'widths' => 'month_1:90', 'hidden_cols' => 'month_2,month_3'], $this->queryOf($remembered));
        self::assertSame(['widths' => 'name:300', 'cols' => 'name,month_1', 'hidden_cols' => 'month_2,month_3'], $this->queryOf($remembered, ['widths' => 'name:300'], named: true), 'A dragged column keeps the hidden ones.');
        self::assertSame(['cols' => 'name,month_2', 'widths' => 'month_1:90'], $this->queryOf($remembered, ['cols' => 'name,month_2'], named: true), 'Columns the address names say by themselves which are off.');
    }

    public function testOnAListWithACalendarARememberedDisplayNamesItsLayoutAndWeekends(): void
    {
        self::assertSame(['cols' => '', 'widths' => '', 'hidden_cols' => '', 'layout' => 'calendar', 'weekends' => '0'], $this->queryOf(['layout' => 'calendar', 'weekends' => false], calendar: true));
        self::assertSame(['cols' => '', 'widths' => '', 'hidden_cols' => '', 'layout' => 'list', 'weekends' => '1'], $this->queryOf([], calendar: true), 'A remembered table wins over a view\'s calendar.');
        self::assertSame(['cols' => '', 'widths' => '', 'hidden_cols' => ''], $this->queryOf(['layout' => 'calendar', 'weekends' => false]), 'A list without a calendar names neither.');
    }

    /**
     * The query WorkingDisplay is asked to read for a person's remembered display.
     *
     * @param array<string, mixed>  $remembered
     * @param array<string, string> $query
     * @param bool                  $named      whether the address names a display, so a read may forget the one remembered
     * @param bool                  $calendar   whether the list can be laid out as a calendar
     *
     * @return array<array-key, mixed>
     */
    private function queryOf(array $remembered, array $query = [], bool $named = false, bool $calendar = false): array
    {
        $working = new class implements WorkingDisplay {
            /** @var array<array-key, mixed> */
            public array $query = [];

            public function read(string $list, array $context, ?array $saved, array $query, array $groups = [], ?array $pins = null, bool $calendar = false): WorkingState
            {
                $this->query = $query;

                return new WorkingState(new ListDisplay([], [], null, null, true), null, [], false, []);
            }
        };
        $states = new readonly class($remembered, $named) implements SavedViewUserStates {
            /**
             * @param array<string, mixed> $remembered
             */
            public function __construct(private array $remembered, private bool $named)
            {
            }

            public function display(string $viewId, string $userId): array
            {
                return $this->remembered;
            }

            public function remember(string $viewId, string $userId, array $display): void
            {
                throw new \LogicException('Nothing is remembered from a read alone.');
            }

            public function forget(string $viewId, string $userId): void
            {
                if (!$this->named) {
                    throw new \LogicException('Nothing is forgotten from a read alone.');
                }
            }
        };
        $actor = self::createStub(ActorRole::class);
        $actor->method('userId')->willReturn('user-1');
        $views = new \ReflectionClass(SavedViews::class)->newInstanceWithoutConstructor();
        $view = new ListView('party.contacts.mine', 'Mine', false, ViewFilter::all(), true, Placement::Primary, id: 'view-1');

        $display = new RememberedDisplay($working, $states, $views, $actor);
        // A list offers no calendar unless it says so.
        $calendar ? $display->read('party.contacts', [], 'party.contacts', $view, $query, calendar: true) : $display->read('party.contacts', [], 'party.contacts', $view, $query);

        return $working->query;
    }
}
