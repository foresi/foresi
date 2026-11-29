<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Shared\Application\Field;

use Foresi\Shared\Application\Api\ScopeGuard;
use Foresi\Shared\Application\Field\CustomFieldPayload;
use Foresi\Shared\Application\Field\FieldRefused;
use Foresi\Shared\Application\Field\ReferenceNames;
use Foresi\Shared\Application\Field\VisibleFields;
use Foresi\Shared\Contract\Field\FieldDefinition;
use Foresi\Shared\Contract\Field\FieldKind;
use Foresi\Shared\Domain\Currency;
use Foresi\Shared\Domain\Money;
use Foresi\Shared\Infrastructure\Field\CustomFieldSchema;
use Foresi\Tests\Shared\Fixtures\Field\StoredFields;
use Foresi\Tests\Shared\Support\FixedActor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Translation\IdentityTranslator;

/**
 * A money field over JSON (ADR 0045): an amount in the field's one currency, the
 * object {amount_minor, currency, minor_units} every amount of the API is, with as
 * many minor units as the currency has (EUR 2, JPY 0, BHD 3). A write may leave out
 * the currency and its minor units, and refuses others; the schema names the currency.
 */
final class CustomFieldMoneyTest extends TestCase
{
    private const string RECORD = 'lent_record';
    private const string RECORD_ID = '0192f1a4-0000-7000-8000-000000000101';

    public function testAnAmountIsWrittenWithItsCurrencyAndItsMinorUnits(): void
    {
        $payload = $this->payload([self::RECORD_ID => [
            'eur' => Money::ofMinor(125050, Currency::of('EUR')),
            'jpy' => Money::ofMinor(1250, Currency::of('JPY')),
            'bhd' => Money::ofMinor(-12345, Currency::of('BHD')),
        ]]);

        self::assertSame([
            'eur' => ['amount_minor' => 125050, 'currency' => 'EUR', 'minor_units' => 2],
            'jpy' => ['amount_minor' => 1250, 'currency' => 'JPY', 'minor_units' => 0],
            'bhd' => ['amount_minor' => -12345, 'currency' => 'BHD', 'minor_units' => 3],
        ], $payload->of(self::RECORD, self::RECORD_ID));
        self::assertSame(['eur' => null, 'jpy' => null, 'bhd' => null], $payload->of(self::RECORD, null));
    }

    public function testAWriteTakesTheAmountWithOrWithoutItsCurrency(): void
    {
        $read = $this->payload()->read(self::RECORD, [
            'eur' => ['amount_minor' => 125050],
            'jpy' => ['amount_minor' => 1250, 'currency' => 'JPY'],
            'bhd' => ['amount_minor' => 12345, 'currency' => 'BHD', 'minor_units' => 3],
        ], false);

        self::assertEquals([
            'eur' => Money::ofMinor(125050, Currency::of('EUR')),
            'jpy' => Money::ofMinor(1250, Currency::of('JPY')),
            'bhd' => Money::ofMinor(12345, Currency::of('BHD')),
        ], $read);
        self::assertSame(['eur' => null], $this->payload()->read(self::RECORD, ['eur' => null], false), 'Null clears it.');
    }

    /**
     * @return iterable<string, array{string, mixed, string}>
     */
    public static function refused(): iterable
    {
        yield 'another currency' => ['eur', ['amount_minor' => 100, 'currency' => 'CZK'], 'The custom field "eur" holds amounts in EUR only, not in CZK.'];
        yield 'other minor units' => ['jpy', ['amount_minor' => 100, 'minor_units' => 2], 'The custom field "jpy" holds amounts in JPY, which has 0 minor units.'];
        yield 'a number alone' => ['eur', 1250, 'The custom field "eur" takes an amount as {"amount_minor": 125000, "currency": "EUR"}, in minor units of EUR.'];
        yield 'a decimal amount' => ['bhd', ['amount_minor' => 12.5], 'takes an amount as'];
        yield 'an amount as text' => ['eur', ['amount_minor' => '1250'], 'takes an amount as'];
        yield 'a key of no amount' => ['eur', ['amount_minor' => 1250, 'amount' => '12.50'], 'takes an amount as'];
        yield 'a list' => ['eur', [1250, 'EUR'], 'takes an amount as'];
    }

    #[DataProvider('refused')]
    public function testAnAmountTheFieldDoesNotTakeIsRefusedAtItsKey(string $key, mixed $value, string $message): void
    {
        try {
            $this->payload()->read(self::RECORD, [$key => $value], false);
            self::fail('Refused.');
        } catch (FieldRefused $refused) {
            self::assertSame([$key, FieldRefused::INVALID, 'invalid_value'], [$refused->key, $refused->translationKey, $refused->reason()]);
            self::assertStringContainsString($message, $refused->getMessage());
        }
    }

    public function testAnEncodedAmountIsMinorUnitsAgain(): void
    {
        self::assertSame(1250, CustomFieldPayload::minorUnits(['amount_minor' => 1250, 'currency' => 'JPY', 'minor_units' => 0]));
        self::assertSame('x', CustomFieldPayload::minorUnits('x'), 'Anything else stays as it is.');
        self::assertSame(['amount_minor' => '1'], CustomFieldPayload::minorUnits(['amount_minor' => '1']));
    }

    public function testTheSchemaAndTheDefinitionNameTheCurrency(): void
    {
        $fields = $this->fields();
        $schema = new CustomFieldSchema($fields, $this->visible($fields), new IdentityTranslator());

        $property = $this->at($schema->of(self::RECORD, false), 'properties', 'bhd');

        self::assertSame(['object', 'null'], $this->at($property, 'type'));
        self::assertSame(['amount_minor'], $this->at($property, 'required'));
        self::assertFalse($this->at($property, 'additionalProperties'));
        self::assertSame(['type' => 'integer', 'description' => 'The amount in minor units of BHD (3 decimals).'], $this->at($property, 'properties', 'amount_minor'));
        self::assertSame(['BHD'], $this->at($property, 'properties', 'currency', 'enum'));
        self::assertSame([3], $this->at($property, 'properties', 'minor_units', 'enum'));
        $description = $this->at($property, 'description');
        self::assertIsString($description);
        self::assertStringContainsString('An amount in BHD, in its minor units', $description);

        $definition = $schema->definition($this->definition('jpy', 'JPY'));
        self::assertSame(['money', 'JPY', 0], [$definition['kind'], $definition['currency'], $definition['minor_units']]);
        $text = $schema->definition(new FieldDefinition('code', self::RECORD, FieldKind::Text, 'test.field.code', [], 'test-fields'));
        self::assertSame([null, null], [$text['currency'], $text['minor_units']], 'Only a money field has a currency.');
    }

    public function testOnlyAMoneyFieldHasAMoneyCurrency(): void
    {
        self::assertSame(Currency::of('JPY'), $this->definition('yen', 'JPY')->moneyCurrency());

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessageIsOrContains('The field "code" is no money field.');
        new FieldDefinition('code', self::RECORD, FieldKind::Text, 'test.field.code', [], 'test-fields')->moneyCurrency();
    }

    public function testADefinitionOfMoneyNamesItsCurrencyAndOnlyItDoes(): void
    {
        self::assertSame(Currency::of('EUR'), $this->definition('eur', 'EUR')->currency());
        self::assertNull(new FieldDefinition('code', self::RECORD, FieldKind::Text, 'test.field.code', [], 'test-fields')->currency());

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('The field "price": a money field names its currency, and only it does.');
        new FieldDefinition('price', self::RECORD, FieldKind::Money, 'test.field.price', [], 'test-fields');
    }

    /**
     * The value at a path of nested arrays.
     */
    private function at(mixed $value, string ...$path): mixed
    {
        foreach ($path as $key) {
            self::assertIsArray($value);
            self::assertArrayHasKey($key, $value);
            $value = $value[$key];
        }

        return $value;
    }

    /**
     * @param array<string, array<string, mixed>> $values
     */
    private function payload(array $values = []): CustomFieldPayload
    {
        $fields = $this->fields($values);

        return new CustomFieldPayload($fields, $this->visible($fields), new ReferenceNames([]));
    }

    /**
     * @param array<string, array<string, mixed>> $values
     */
    private function fields(array $values = []): StoredFields
    {
        return new StoredFields([$this->definition('eur', 'EUR'), $this->definition('jpy', 'JPY'), $this->definition('bhd', 'BHD')], $values);
    }

    private function visible(StoredFields $fields): VisibleFields
    {
        return new VisibleFields($fields, FixedActor::staff(), new readonly class implements ScopeGuard {
            public function require(string $scope): void
            {
                throw new \DomainException('No token.');
            }

            public function allows(string $scope): bool
            {
                return false;
            }
        });
    }

    private function definition(string $key, string $currency): FieldDefinition
    {
        return new FieldDefinition($key, self::RECORD, FieldKind::Money, 'test.field.'.$key, [], 'test-fields', currency: $currency);
    }
}
