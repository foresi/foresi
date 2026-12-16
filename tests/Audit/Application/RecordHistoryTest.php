<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Audit\Application;

use Foresi\Audit\Application\AuditTrail;
use Foresi\Audit\Application\HistoryStep;
use Foresi\Audit\Application\RecordHistory;
use Foresi\Audit\Domain\ActorKind;
use Foresi\Audit\Domain\AuditAction;
use Foresi\Audit\Domain\AuditEntry;
use Foresi\Shared\Application\ActorRole;
use Foresi\Shared\Application\Field\FieldProperties;
use Foresi\Shared\Application\Field\VisibleFields;
use Foresi\Shared\Contract\Field\FieldDefinition;
use Foresi\Shared\Contract\Field\FieldKind;
use Foresi\Shared\Contract\Field\Fields;
use Foresi\Tests\Audit\Fixtures\AuditedGroup;
use Foresi\Tests\Audit\Fixtures\AuditedList;
use Foresi\Tests\Audit\Fixtures\AuditedListItem;
use Foresi\Tests\Shared\Support\FixedActor;
use PHPUnit\Framework\TestCase;

/**
 * The history of a record, here a list with the test-only group as its custom
 * fields: "open" is open to guests, "staff" is not.
 */
final class RecordHistoryTest extends TestCase
{
    private const string USER = '0192f1a4-0000-7000-8000-0000000000a1';
    private const array FIELDS = ['name' => 'field.name', 'title' => 'field.name', 'note' => 'field.note'];

    public function testTheStepsAreNewestFirstWithWhoAndWhenAndWhatChanged(): void
    {
        $steps = $this->history([
            $this->entry(AuditedList::class, ['name' => [null, 'A']], 1, AuditAction::Created),
            $this->entry(AuditedList::class, ['name' => ['A', 'B'], 'secret' => [1, 2]], 2),
            $this->entry(AuditedList::class, ['note' => ['', 'C']], 3, user: null),
        ]);

        self::assertEquals([
            new HistoryStep($this->at(3), null, null, ['field.note']),
            new HistoryStep($this->at(2), self::USER, null, ['field.name']),
            new HistoryStep($this->at(1), self::USER, HistoryStep::CREATED, []),
        ], $steps);
    }

    public function testTheLabelOfTwoPropertiesIsToldOnce(): void
    {
        self::assertSame([['field.name', 'field.note']], $this->fields([$this->entry(AuditedList::class, ['name' => [1, 2], 'title' => [1, 2], 'note' => [1, 2]], 1)]));
    }

    public function testACreationWithItsCustomFieldsIsOneStepThatNamesNoField(): void
    {
        foreach ([[AuditedList::class, AuditedGroup::class], [AuditedGroup::class, AuditedList::class]] as $classes) {
            $steps = $this->history(array_map(fn (string $class): AuditEntry => $this->entry($class, ['name' => [null, 'A'], 'open' => [null, 'A']], 1, AuditAction::Created), $classes));

            self::assertEquals([new HistoryStep($this->at(1), self::USER, HistoryStep::CREATED, [])], $steps);
        }
    }

    public function testACustomFieldIsToldByItsLabelWithTheBuiltInOnesOfItsSave(): void
    {
        self::assertSame([['field.name', 'label.open', 'label.staff']], $this->fields([
            $this->entry(AuditedList::class, ['name' => ['A', 'B']], 1),
            // The first value creates the row of the custom fields: that is no creation of the record.
            $this->entry(AuditedGroup::class, ['open' => [null, 'A'], 'staff' => [null, 'B'], 'removed' => [null, 'C']], 1, AuditAction::Created),
        ]));
    }

    public function testACustomFieldTheActorDoesNotSeeIsNotNamed(): void
    {
        $entries = [
            $this->entry(AuditedGroup::class, ['open' => [null, 'A'], 'staff' => [null, 'B']], 1),
            $this->entry(AuditedGroup::class, ['staff' => ['B', 'C']], 2),
            $this->entry(AuditedList::class, ['note' => ['', 'A']], 3),
            $this->entry(AuditedGroup::class, ['staff' => ['C', null]], 3, AuditAction::Deleted),
        ];

        self::assertSame([['field.note'], ['label.open']], $this->fields($entries, FixedActor::guest()), 'A step of hidden fields alone is left out.');
        self::assertSame([['field.note', 'label.staff'], ['label.staff'], ['label.open', 'label.staff']], $this->fields($entries, FixedActor::staff()));
    }

    public function testWhatIsNotTheRecordsOwnIsNotTold(): void
    {
        self::assertSame([], $this->history([
            // Another entity under the record with a property named as one of the record's, created and changed.
            $this->entry(AuditedListItem::class, ['name' => [null, 'A']], 1, AuditAction::Created),
            $this->entry(AuditedListItem::class, ['name' => ['A', 'B']], 2),
            // A property the module does not name.
            $this->entry(AuditedList::class, ['updatedAt' => ['A', 'B']], 3),
        ]));
    }

    public function testTheEventIsWhatTheModuleSaysOfTheChangesOfTheRecord(): void
    {
        $event = static fn (array $changes): ?string => \array_key_exists('archivedAt', $changes) ? 'archived' : null;
        $steps = $this->history([
            $this->entry(AuditedList::class, ['archivedAt' => [null, 'A']], 1, correlation: 'a'),
            $this->entry(AuditedList::class, ['note' => ['', 'A']], 1, correlation: 'a'),
            // Not of another entity.
            $this->entry(AuditedListItem::class, ['archivedAt' => [null, 'A']], 2),
            $this->entry(AuditedList::class, ['note' => ['A', 'B']], 3),
        ], event: $event);

        self::assertEquals([
            new HistoryStep($this->at(3), self::USER, null, ['field.note']),
            new HistoryStep($this->at(1), self::USER, 'archived', ['field.note']),
        ], $steps);
    }

    public function testAnEventAloneIsAStep(): void
    {
        $steps = $this->history([$this->entry(AuditedList::class, ['archivedAt' => [null, 'A']], 1)], event: static fn (): string => 'archived');

        self::assertEquals([new HistoryStep($this->at(1), self::USER, 'archived', [])], $steps);
    }

    public function testALinkTheCallerNamesIsToldByNameBesideTheFieldsOfItsSave(): void
    {
        $linked = static function (string $class, array $changes): ?array {
            $name = $changes['name'] ?? null;
            if (AuditedListItem::class !== $class || !\is_array($name)) {
                return null;
            }

            $named = $name[1] ?? $name[0];

            return \is_string($named) ? ['name' => $named, 'removed' => null === $name[1]] : null;
        };
        $steps = $this->history([
            $this->entry(AuditedListItem::class, ['name' => [null, 'Urgent']], 1, AuditAction::Created, correlation: 'a'),
            $this->entry(AuditedListItem::class, ['name' => [null, 'VIP']], 1, AuditAction::Created, correlation: 'a'),
            $this->entry(AuditedList::class, ['note' => ['', 'A']], 1, correlation: 'a'),
            $this->entry(AuditedListItem::class, ['name' => ['Urgent', null]], 2, AuditAction::Deleted),
            // An entry the caller does not name is left out, as without it.
            $this->entry(AuditedListItem::class, ['position' => [1, 2]], 3),
        ], linked: $linked);

        self::assertEquals([
            new HistoryStep($this->at(2), self::USER, null, [], [], ['Urgent']),
            new HistoryStep($this->at(1), self::USER, null, ['field.note'], ['Urgent', 'VIP']),
        ], $steps);
    }

    /**
     * @param list<AuditEntry> $entries
     *
     * @return list<list<string>>
     */
    private function fields(array $entries, ?ActorRole $actor = null): array
    {
        return array_map(static fn (HistoryStep $step): array => $step->fields, $this->history($entries, $actor));
    }

    /**
     * @param list<AuditEntry>                                                                                $entries
     * @param (\Closure(array<string, array<mixed>>): (string|null))|null                                     $event
     * @param (\Closure(string, array<string, array<mixed>>): (array{name: string, removed: bool}|null))|null $linked
     *
     * @return list<HistoryStep>
     */
    private function history(array $entries, ?ActorRole $actor = null, ?\Closure $event = null, ?\Closure $linked = null): array
    {
        $definitions = [];
        foreach (['open' => true, 'staff' => false] as $key => $guests) {
            $definitions[$key] = new FieldDefinition($key, 'list', FieldKind::Text, 'label.'.$key, [], 'test', guests: $guests);
        }
        $trail = self::createStub(AuditTrail::class);
        $trail->method('rootHistory')->willReturnMap([[AuditedList::class, 'a', $entries]]);
        $properties = self::createStub(FieldProperties::class);
        $properties->method('definitionOf')->willReturnCallback(static fn (string $class, string $property): ?FieldDefinition => AuditedGroup::class === $class ? $definitions[$property] ?? null : null);
        $fields = self::createStub(Fields::class);
        $fields->method('definition')->willReturnCallback(static fn (string $record, string $key): ?FieldDefinition => 'list' === $record ? $definitions[$key] ?? null : null);

        return new RecordHistory($trail, $properties, new VisibleFields($fields, $actor ?? FixedActor::staff()))->of(AuditedList::class, 'a', self::FIELDS, $event, $linked);
    }

    /**
     * @param array<string, array<mixed>> $changes
     */
    private function entry(string $class, array $changes, int $second, AuditAction $action = AuditAction::Updated, ?string $user = self::USER, ?string $correlation = null): AuditEntry
    {
        return new AuditEntry($class, 'a', $action, $changes, $user, ActorKind::User, $this->at($second), $correlation, AuditedList::class, 'a');
    }

    private function at(int $second): \DateTimeImmutable
    {
        return new \DateTimeImmutable('2026-11-01 10:00:0'.$second);
    }
}
