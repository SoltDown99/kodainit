<?php

namespace KodaInit\Tests\Services;

use KodaInit\Services\DockerLauncher;
use KodaInit\Services\ProcessRunner;
use KodaInit\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Process\Exception\ProcessFailedException;

/**
 * Uses a fake "docker" that records its arguments, so the exact commands
 * can be checked without Docker.
 */
final class DockerLauncherTest extends TestCase
{
    private string $projectPath;

    private string $log;

    protected function setUp(): void
    {
        parent::setUp();

        $this->projectPath = $this->makeTempDir();
        $this->log = $this->makeTempDir() . '/docker.log';
    }

    public function testBuildAndUpRunComposeInTheProjectDirectory(): void
    {
        $this->fakeDocker($this->log, 'pwd >> ' . escapeshellarg($this->log));

        $launcher = $this->launcher();
        $launcher->build($this->projectPath);
        $launcher->up($this->projectPath);

        $this->assertSame([
            '[compose][build]',
            realpath($this->projectPath),
            '[compose][up][-d]',
            realpath($this->projectPath),
        ], $this->loggedLines());
    }

    public function testExecRunsAsWwwDataInTheAppService(): void
    {
        $this->fakeDocker($this->log);

        $this->launcher()->exec($this->projectPath, ['php', 'artisan', 'migrate', '--force']);

        $this->assertSame(
            ['[compose][exec][-T][--user][www-data][app][php][artisan][migrate][--force]'],
            $this->loggedLines()
        );
    }

    public function testExecPassesEnvironmentValuesOutsideTheCommandLine(): void
    {
        $this->fakeDocker(
            $this->log,
            'printf "env=%s|%s\n" "$KODA_ADMIN_EMAIL" "$KODA_ADMIN_PASSWORD" >> ' . escapeshellarg($this->log)
        );

        $password = 'p@ss "w0rd" $HOME; `id`';

        $this->launcher()->exec(
            $this->projectPath,
            ['php', 'artisan', 'tinker'],
            ['KODA_ADMIN_EMAIL' => 'admin@example.com', 'KODA_ADMIN_PASSWORD' => $password]
        );

        [$arguments, $env] = $this->loggedLines();

        // Only the names are on the command line ("-e NAME"), never the values.
        $this->assertSame(
            '[compose][exec][-T][--user][www-data][-e][KODA_ADMIN_EMAIL][-e][KODA_ADMIN_PASSWORD][app][php][artisan][tinker]',
            $arguments
        );
        $this->assertStringNotContainsString('p@ss', $arguments);

        // The values reach Compose through its environment, unchanged.
        $this->assertSame("env=admin@example.com|{$password}", $env);
    }

    public function testExecFailsWhenTheCommandFails(): void
    {
        $this->fakeDocker($this->log, 'echo "boom" >&2; exit 3');

        $this->expectException(ProcessFailedException::class);
        $this->expectExceptionMessage('boom');

        $this->launcher()->exec($this->projectPath, ['php', 'artisan', 'migrate']);
    }

    public function testDownRemovesContainersVolumesAndImages(): void
    {
        $this->fakeDocker($this->log);

        $this->assertTrue($this->launcher()->down($this->projectPath));

        $this->assertSame(
            ['[compose][down][--volumes][--remove-orphans][--rmi][local]'],
            $this->loggedLines()
        );
    }

    public function testDownReportsFailureWithoutThrowing(): void
    {
        $this->fakeDocker($this->log, 'exit 1');

        $this->assertFalse($this->launcher()->down($this->projectPath));
    }

    public function testDownDoesNotThrowWhenDockerIsMissing(): void
    {
        $this->useFakeBinDir(false);

        $this->assertFalse($this->launcher()->down($this->projectPath));
    }

    #[DataProvider('healthyPsOutputs')]
    public function testWaitForDatabaseAcceptsEveryComposePsFormat(string $psOutput): void
    {
        $this->fakeDockerPs($psOutput);

        $this->launcher()->waitForDatabase($this->projectPath, 0);

        $this->assertSame(
            ['[compose][ps][--status][running][--format][json][postgres]'],
            $this->loggedLines()
        );
    }

    public static function healthyPsOutputs(): iterable
    {
        $container = ['Name' => 'blog-postgres-1', 'Service' => 'postgres', 'State' => 'running', 'Health' => 'healthy'];

        // Docker Compose >= 2.21: one JSON object per line.
        yield 'object per line' => [json_encode($container) . "\n"];

        // Docker Compose < 2.21: a JSON array.
        yield 'array' => [json_encode([$container])];
    }

    #[DataProvider('notHealthyPsOutputs')]
    public function testWaitForDatabaseTimesOutWithTheLastStatus(string $psOutput, string $status): void
    {
        $this->fakeDockerPs($psOutput);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage("PostgreSQL did not become healthy in time (last status: {$status}).");

        $this->launcher()->waitForDatabase($this->projectPath, 0);
    }

    public static function notHealthyPsOutputs(): iterable
    {
        yield 'starting'    => [json_encode(['Service' => 'postgres', 'Health' => 'starting']), 'starting'];
        yield 'not running' => ['', 'unknown'];
        yield 'garbage'     => ['not json', 'unknown'];
    }

    public function testWaitForAppReturnsOnceTheContainerRuns(): void
    {
        $this->fakeDockerPs(json_encode(['Service' => 'app', 'State' => 'running']));

        $this->launcher()->waitForApp($this->projectPath, 0);

        $this->assertSame(
            ['[compose][ps][--status][running][--format][json][app]'],
            $this->loggedLines()
        );
    }

    public function testWaitForAppTimesOut(): void
    {
        $this->fakeDockerPs('');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Application container did not start.');

        $this->launcher()->waitForApp($this->projectPath, 0);
    }

    private function launcher(): DockerLauncher
    {
        return new DockerLauncher(new ProcessRunner(new BufferedOutput()));
    }

    /**
     * Fake docker whose `compose ps` prints $output.
     */
    private function fakeDockerPs(string $output): void
    {
        $file = $this->makeTempDir() . '/ps.json';
        file_put_contents($file, $output);

        $this->fakeDocker($this->log, 'if [ "$2" = ps ]; then cat ' . escapeshellarg($file) . '; fi');
    }

    /**
     * @return list<string>
     */
    private function loggedLines(): array
    {
        return file($this->log, FILE_IGNORE_NEW_LINES);
    }
}
