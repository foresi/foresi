<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Party\Integration\Country;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Process\Process;

/**
 * Two first-run setups of the firm at once, in real processes, on the database
 * the suite runs on and always on a file SQLite database, as the invoicing race
 * tests do: the instance gets one firm with one VAT status, and the other setup
 * is refused with firm_exists.
 */
#[Group('race')]
final class FirmSetUpRaceTest extends KernelTestCase
{
    private const string WORKER = 'tests/Party/Infrastructure/Support/firm-setup-race.php';
    private const int ROUNDS = 3;
    private const float START_DELAY = 3.0;

    private ?string $sqliteFile = null;

    protected function setUp(): void
    {
        self::bootKernel();
    }

    protected function tearDown(): void
    {
        if (null !== $this->sqliteFile) {
            foreach (['', '-journal', '-wal', '-shm'] as $suffix) {
                if (is_file($this->sqliteFile.$suffix)) {
                    unlink($this->sqliteFile.$suffix);
                }
            }
        }
        parent::tearDown();
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function databases(): iterable
    {
        yield 'file SQLite' => ['sqlite'];
        if (str_starts_with(self::suiteUrl(), 'postgres')) {
            yield 'PostgreSQL' => ['postgresql'];
        }
    }

    #[DataProvider('databases')]
    public function testTwoSetUpsMakeOneFirm(string $kind): void
    {
        $url = self::suiteUrl();
        if ('sqlite' === $kind) {
            $this->sqliteFile = sys_get_temp_dir().'/foresi-firm-race-'.bin2hex(random_bytes(4)).'.db';
            $url = 'sqlite:///'.$this->sqliteFile;
        }

        for ($round = 0; $round < self::ROUNDS; ++$round) {
            $this->process($url, ['seed'])->mustRun();
            $startAt = \sprintf('%.6F', microtime(true) + self::START_DELAY);
            $processes = [$this->process($url, ['run', 'First Example s.r.o.', $startAt]), $this->process($url, ['run', 'Second Example s.r.o.', $startAt])];
            foreach ($processes as $process) {
                $process->start();
            }
            $results = [];
            foreach ($processes as $process) {
                $process->wait();
                self::assertTrue($process->isSuccessful(), $process->getErrorOutput().$process->getOutput());
                /** @var array{result: string} $outcome */
                $outcome = json_decode($process->getOutput(), true, 4, \JSON_THROW_ON_ERROR);
                $results[] = $outcome['result'];
            }
            sort($results);
            self::assertSame(['created', 'firm_exists'], $results, 'one setup made the firm, the other found it');

            $inspect = $this->process($url, ['inspect']);
            $inspect->mustRun();
            /** @var array{firms: list<string>, vat_statuses: int} $stored */
            $stored = json_decode($inspect->getOutput(), true, 4, \JSON_THROW_ON_ERROR);
            self::assertCount(1, $stored['firms']);
            self::assertSame(1, $stored['vat_statuses']);
        }
    }

    private static function suiteUrl(): string
    {
        $url = $_SERVER['DATABASE_URL'] ?? '';

        return \is_string($url) ? $url : '';
    }

    /**
     * @param list<string> $arguments
     */
    private function process(string $url, array $arguments): Process
    {
        $root = self::getContainer()->getParameter('kernel.project_dir');

        return new Process([\PHP_BINARY, self::WORKER, ...$arguments], $root, ['DATABASE_URL' => $url, 'APP_ENV' => 'test'], null, 180);
    }
}
