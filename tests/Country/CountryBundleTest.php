<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Country;

use Foresi\Country\CountryBundle;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * The settings of the Country module: the Peppol address of the firm.
 */
final class CountryBundleTest extends TestCase
{
    public function testWithoutASettingThereIsNoSellersAddress(): void
    {
        self::assertSame(['', ''], $this->seller([]));
        self::assertSame(['', ''], $this->seller(['peppol' => ['seller' => null]]));
        self::assertSame(['', ''], $this->seller(['peppol' => ['seller' => ['scheme' => '', 'id' => '']]]));
    }

    public function testASellersAddress(): void
    {
        self::assertSame(['0088', '1548079098355'], $this->seller(['peppol' => ['seller' => ['scheme' => '0088', 'id' => '1548079098355']]]));
        self::assertSame(['9929', 'CZ12345679'], $this->seller(['peppol' => ['seller' => ['scheme' => '9929', 'id' => 'CZ12345679']]]));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function refused(): iterable
    {
        yield 'a scheme alone' => [['scheme' => '0088'], 'A Peppol address needs both its scheme and its id.'];
        yield 'an id alone' => [['id' => 'CZ12345679'], 'A Peppol address needs both its scheme and its id.'];
        yield 'an unknown scheme' => [['scheme' => '0037', 'id' => '1'], '"0037" is no Peppol scheme'];
        yield 'a scheme without quotes' => [['scheme' => 9929, 'id' => 'CZ12345679'], '9929 is no Peppol scheme; write its code in quotes'];
        yield 'an id without quotes' => [['scheme' => '0088', 'id' => 1548079098355], 'A Peppol id is a text; write it in quotes.'];
    }

    /**
     * @param array<string, mixed> $seller
     */
    #[DataProvider('refused')]
    public function testAnIncompleteOrUnknownAddressIsRefused(array $seller, string $message): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessageIsOrContains($message);

        $this->seller(['peppol' => ['seller' => $seller]]);
    }

    /**
     * @param array<string, mixed> $config
     *
     * @return array{mixed, mixed}
     */
    private function seller(array $config): array
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.environment', 'test');
        $container->setParameter('kernel.build_dir', sys_get_temp_dir());
        $extension = new CountryBundle()->getContainerExtension();
        self::assertNotNull($extension);
        self::assertSame('foresi_country', $extension->getAlias());
        $extension->load([$config], $container);

        return [$container->getParameter('country.peppol_seller_scheme'), $container->getParameter('country.peppol_seller_id')];
    }
}
