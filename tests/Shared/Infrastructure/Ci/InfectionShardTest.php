<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Shared\Infrastructure\Ci;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

/**
 * bin/infection-shard, which CI splits mutation testing with: the times a stopped or a lost
 * shard leaves behind, and what the gate says about such a shard.
 */
#[CoversNothing]
final class InfectionShardTest extends TestCase
{
    private const string FINISHED = 'src/Shared/SharedBundle.php';
    private const string NOT_REACHED = 'bin/infection-shard';

    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/infection-shard-test-'.bin2hex(random_bytes(6));
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->directory);
    }

    public function testAFileAStoppedShardNeverReachedStaysUnmeasured(): void
    {
        self::assertSame([self::FINISHED => 2.5], $this->times([], [], false));
    }

    public function testAFileAStoppedShardNeverReachedKeepsTheTimeItHad(): void
    {
        self::assertSame([self::NOT_REACHED => 40.0, self::FINISHED => 2.5], $this->times([self::NOT_REACHED => 40, self::FINISHED => 9], [], false));
    }

    public function testAStoppedFileKeepsItsPartOnlyWhenThatIsLongerThanItsEstimate(): void
    {
        self::assertSame([self::FINISHED => 2.5], $this->times([], [self::NOT_REACHED => 1], false));
        self::assertSame([self::NOT_REACHED => 9000.0, self::FINISHED => 2.5], $this->times([], [self::NOT_REACHED => 9_000_000], false));
    }

    public function testAFileWithoutMutantsTakesNoTimeInAShardThatFinished(): void
    {
        self::assertSame([self::NOT_REACHED => 0.0, self::FINISHED => 2.5], $this->times([self::NOT_REACHED => 40], [], true));
    }

    public function testTheTimesOfALostShardAreKept(): void
    {
        $this->write('previous.json', ['src/A.php' => 1, 'src/Lost.php' => 7]);
        $this->write('shards/times-1.json', ['src/A.php' => 3.5]);

        $process = $this->shard('collect', $this->directory.'/previous.json', $this->directory.'/shards');

        self::assertSame(['src/A.php' => 3.5, 'src/Lost.php' => 7.0], $this->decode($process));
    }

    public function testARunThatMeasuredNothingIsNotKept(): void
    {
        $this->write('previous.json', ['src/A.php' => 1]);

        $process = $this->shard('collect', $this->directory.'/previous.json', $this->directory);

        self::assertSame(1, $process->getExitCode());
        self::assertSame('', $process->getOutput());
    }

    public function testTheGateNamesTheShardsThatTimedOutOrWereLost(): void
    {
        $this->write('shards/shard-1.files.json', ['index' => 1, 'count' => 2, 'files' => ['src/A.php']]);

        $process = $this->shard('merge', $this->directory.'/shards');

        self::assertSame(1, $process->getExitCode());
        self::assertSame(
            "Shard 1 of 2 timed out or was stopped: it left no summary.\nShard 2 of 2 was lost: it left no result.\n",
            $process->getErrorOutput(),
        );
    }

    /**
     * The times of a shard of two files: one finished in 2.5 seconds, one was not finished.
     *
     * @param array<string, int> $previous
     * @param array<string, int> $parts    the milliseconds measured of a file that did not finish
     *
     * @return array<string, float>
     */
    private function times(array $previous, array $parts, bool $complete): array
    {
        $log = "##teamcity[testStarted name='m' nodeId='1' locationHint='infection://".self::FINISHED."::1']\n"
            ."##teamcity[testFailed name='m' nodeId='1' duration='2500']\n"
            ."##teamcity[testSuiteFinished name='".self::FINISHED."' nodeId='0']\n";
        foreach ($parts as $path => $milliseconds) {
            $log .= "##teamcity[testStarted name='n' nodeId='2' locationHint='infection://$path::1']\n"
                ."##teamcity[testFinished name='n' nodeId='2' duration='$milliseconds']\n";
        }
        file_put_contents($this->directory.'/teamcity.log', $log);
        file_put_contents($this->directory.'/files.txt', self::NOT_REACHED."\n".self::FINISHED."\n");
        $this->write('previous.json', $previous);
        if ($complete) {
            $this->write('summary.json', ['stats' => []]);
        }

        return $this->decode($this->shard('times', $this->directory.'/teamcity.log', $this->directory.'/files.txt', $this->directory.'/previous.json', $this->directory.'/summary.json'));
    }

    /**
     * @return array<string, float>
     */
    private function decode(Process $process): array
    {
        self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $times = json_decode($process->getOutput(), true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($times);
        $result = [];
        foreach ($times as $path => $seconds) {
            self::assertIsString($path);
            self::assertIsNumeric($seconds);
            $result[$path] = (float) $seconds;
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function write(string $name, array $data): void
    {
        new Filesystem()->dumpFile($this->directory.'/'.$name, json_encode($data, \JSON_THROW_ON_ERROR));
    }

    private function shard(string ...$arguments): Process
    {
        $process = new Process([\PHP_BINARY, 'bin/infection-shard', ...array_values($arguments)], \dirname(__DIR__, 4));
        $process->run();

        return $process;
    }
}
