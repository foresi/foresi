<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Identity\Infrastructure\Migration;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\Table;
use Foresi\Identity\Infrastructure\Security\FirewallPasswordHashing;
use Foresi\Identity\Migrations\Version20261217100000;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactoryInterface;

/**
 * A person may have no password (ADR 0060); going back down gives such a person a
 * value no password matches before the column is required again, so the way back
 * neither fails on them nor lets anyone in.
 */
final class NoPasswordMigrationTest extends KernelTestCase
{
    private Connection $connection;

    protected function setUp(): void
    {
        require_once \dirname(__DIR__, 4).'/src/Identity/migrations/Version20261217100000.php';
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    }

    public function testUpLetsThePasswordBeMissing(): void
    {
        $schema = $this->schema(notNull: true);

        $this->migration()->up($schema);

        self::assertFalse($schema->getTable('app_user')->getColumn('password_hash')->getNotnull());
    }

    public function testDownFillsTheMissingPasswordsBeforeRequiringThem(): void
    {
        $schema = $this->schema(notNull: false);
        $migration = $this->migration();

        $migration->down($schema);

        self::assertTrue($schema->getTable('app_user')->getColumn('password_hash')->getNotnull());
        $sql = $migration->getSql();
        self::assertCount(1, $sql, 'The schema change itself is the tool\'s to plan after this statement.');
        self::assertSame('UPDATE app_user SET password_hash = ? WHERE password_hash IS NULL', $sql[0]->getStatement());
        self::assertSame([Version20261217100000::NO_PASSWORD], $sql[0]->getParameters());
    }

    public function testNoPasswordMatchesTheValueOfTheWayBack(): void
    {
        // The hasher the sign-in form checks against, built here: an installation where nothing else hashes removes the service.
        $hashing = new FirewallPasswordHashing(self::getContainer()->get(PasswordHasherFactoryInterface::class));

        foreach (['!', '', 'password', 'a-long-and-good-password'] as $password) {
            self::assertFalse($hashing->verify(Version20261217100000::NO_PASSWORD, $password), $password);
        }
        self::assertTrue($hashing->verify($hashing->hash('a-long-and-good-password'), 'a-long-and-good-password'));
    }

    private function schema(bool $notNull): Schema
    {
        $table = Table::editor()
            ->setUnquotedName('app_user')
            ->setColumns(
                Column::editor()->setUnquotedName('id')->setTypeName('guid')->create(),
                Column::editor()->setUnquotedName('password_hash')->setTypeName('string')->setLength(255)->setNotNull($notNull)->create(),
            )
            ->create();

        return new Schema()->edit()->addTable($table)->create();
    }

    private function migration(): Version20261217100000
    {
        return new Version20261217100000($this->connection, new NullLogger());
    }
}
