<?php

namespace KodaInit\Tests\Commands;

use KodaInit\Application;
use KodaInit\Tests\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Runs `koda init` end to end with fake "composer" and "docker"
 * executables: the fake create-project writes a Laravel 12 .env, and the
 * fake docker records every call and reports healthy containers.
 */
final class InitCommandTest extends TestCase
{
    private const ENV_FIXTURE = __DIR__ . '/../Fixtures/laravel-12.env.example';

    private string $workingDir;

    private string $originalDir;

    private string $dockerLog;

    protected function setUp(): void
    {
        parent::setUp();

        $this->originalDir = getcwd();
        $this->workingDir = $this->makeTempDir();
        $this->dockerLog = $this->makeTempDir() . '/docker.log';

        chdir($this->workingDir);
    }

    protected function tearDown(): void
    {
        chdir($this->originalDir);

        parent::tearDown();
    }

    public function testRejectsAnInvalidNameAndSuggestsOne(): void
    {
        $tester = $this->runInit(['name' => 'My App']);

        $this->assertSame(Command::INVALID, $tester->getStatusCode());
        $this->assertStringContainsString("Invalid project name 'My App'", $tester->getErrorOutput());
        $this->assertStringContainsString('Did you mean: my-app', $tester->getErrorOutput());
        $this->assertDirectoryIsEmpty($this->workingDir);
    }

    public function testRejectsAnInvalidNameWithoutSuggestion(): void
    {
        $tester = $this->runInit(['name' => '!!!']);

        $this->assertSame(Command::INVALID, $tester->getStatusCode());
        $this->assertStringNotContainsString('Did you mean', $tester->getErrorOutput());
    }

    public function testShowsErrorsEvenWhenQuiet(): void
    {
        $tester = $this->runInit(['name' => 'My App'], OutputInterface::VERBOSITY_QUIET);

        $this->assertStringContainsString('Did you mean: my-app', $tester->getErrorOutput());
        $this->assertSame('', $tester->getDisplay());
    }

    public function testRefusesAnExistingDirectory(): void
    {
        mkdir($this->workingDir . '/blog');
        file_put_contents($this->workingDir . '/blog/keep.txt', 'mine');

        $tester = $this->runInit(['name' => 'blog']);

        $this->assertSame(Command::FAILURE, $tester->getStatusCode());
        $this->assertStringContainsString('already exists', $tester->getErrorOutput());
        $this->assertFileExists($this->workingDir . '/blog/keep.txt');
    }

    public function testStopsBeforeCreatingAnythingWhenRequirementsAreMissing(): void
    {
        $this->useFakeBinDir(false);

        $tester = $this->runInit(['name' => 'blog']);

        $this->assertSame(Command::FAILURE, $tester->getStatusCode());
        $this->assertStringContainsString('Composer is not installed', $tester->getErrorOutput());
        $this->assertStringContainsString('Nothing was created', $tester->getErrorOutput());
        $this->assertDirectoryIsEmpty($this->workingDir);
    }

    public function testRejectsAnInvalidPortOption(): void
    {
        $this->fakeTools();

        $tester = $this->runInit(['name' => 'blog', '--port' => 'http']);

        $this->assertSame(Command::FAILURE, $tester->getStatusCode());
        $this->assertStringContainsString('--port: Port must be a number.', $tester->getErrorOutput());
        $this->assertDirectoryIsEmpty($this->workingDir);
    }

    public function testRejectsTheSamePortForBothServices(): void
    {
        $this->fakeTools();

        $tester = $this->runInit(['name' => 'blog', '--port' => '18888', '--db-port' => '18888']);

        $this->assertSame(Command::FAILURE, $tester->getStatusCode());
        $this->assertStringContainsString('--db-port: Port 18888 is already used by another service', $tester->getErrorOutput());
    }

    public function testCreatesTheProject(): void
    {
        $this->fakeTools();

        [$appPort, $dbPort] = $this->freePorts();

        $tester = $this->runInit(['name' => 'blog', '--port' => (string) $appPort, '--db-port' => (string) $dbPort]);

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getErrorOutput());

        $project = $this->workingDir . '/blog';

        $this->assertFileExists($project . '/docker-compose.yml');
        $this->assertStringContainsString("APP_PORT={$appPort}\n", file_get_contents($project . '/.env'));
        $this->assertStringContainsString("FORWARD_DB_PORT={$dbPort}\n", file_get_contents($project . '/.env'));

        $this->assertSame([
            '[compose][build]',
            '[compose][up][-d]',
            '[compose][ps][--status][running][--format][json][postgres]',
            '[compose][ps][--status][running][--format][json][app]',
            '[compose][exec][-T][--user][www-data][app][composer][require][filament/filament:^4.0]',
            '[compose][exec][-T][--user][www-data][app][php][artisan][filament:install][--panels]',
            '[compose][exec][-T][--user][www-data][app][php][artisan][migrate][--force]',
        ], array_slice($this->dockerCalls(), 0, 7));

        $this->assertStringStartsWith(
            '[compose][exec][-T][--user][www-data][-e][KODA_ADMIN_NAME][-e][KODA_ADMIN_EMAIL][-e][KODA_ADMIN_PASSWORD][app][php][artisan][tinker]',
            $this->dockerCalls()[7]
        );

        $display = $tester->getDisplay();

        $this->assertMatchesRegularExpression(
            '/Creating Laravel 12 project: blog.*Generating Docker configuration.*Configuring environment'
            . '.*Building Docker images.*Starting containers.*Waiting for PostgreSQL'
            . '.*Waiting for application container.*Installing Filament 4.*Running database migrations'
            . '.*Creating administrator account.*Project created successfully/s',
            $display
        );
        $this->assertStringContainsString('Project created successfully', $display);
        $this->assertStringContainsString("Application URL: http://localhost:{$appPort}", $display);
        $this->assertStringContainsString("PostgreSQL: localhost:{$dbPort}", $display);
        $this->assertStringContainsString('Admin Email: admin@koda.local', $display);
    }

    public function testRollsBackWhenAStepFails(): void
    {
        $this->fakeTools(failOn: 'migrate');

        $tester = $this->runInit(['name' => 'blog']);

        $this->assertSame(Command::FAILURE, $tester->getStatusCode());
        $this->assertStringContainsString('Project creation failed.', $tester->getErrorOutput());
        $this->assertStringContainsString('migrate failed', $tester->getErrorOutput());
        $this->assertStringContainsString('Rollback complete.', $tester->getDisplay());

        $this->assertSame('[compose][down][--volumes][--remove-orphans][--rmi][local]', last($this->dockerCalls()));
        $this->assertDirectoryDoesNotExist($this->workingDir . '/blog');
    }

    public function testKeepsEverythingWithKeepOnFailure(): void
    {
        $this->fakeTools(failOn: 'migrate');

        $tester = $this->runInit(['name' => 'blog', '--keep-on-failure' => true]);

        $this->assertSame(Command::FAILURE, $tester->getStatusCode());
        $this->assertStringContainsString('--keep-on-failure set', $tester->getErrorOutput());
        $this->assertStringContainsString('Clean up manually with:', $tester->getErrorOutput());

        $this->assertNotContains('[compose][down][--volumes][--remove-orphans][--rmi][local]', $this->dockerCalls());
        $this->assertDirectoryExists($this->workingDir . '/blog');
    }

    public function testShowsTheFailureWhenQuiet(): void
    {
        $this->fakeTools(failOn: 'migrate');

        $tester = $this->runInit(['name' => 'blog'], OutputInterface::VERBOSITY_QUIET);

        $this->assertSame(Command::FAILURE, $tester->getStatusCode());
        $this->assertSame('', $tester->getDisplay());
        $this->assertStringContainsString('Project creation failed.', $tester->getErrorOutput());
        $this->assertDirectoryDoesNotExist($this->workingDir . '/blog');
    }

    /**
     * Fake composer and docker that behave like a working installation.
     *
     * @param string|null $failOn Make `docker compose exec` fail when this
     *                            word appears in the command.
     */
    private function fakeTools(?string $failOn = null): void
    {
        $fixture = escapeshellarg(self::ENV_FIXTURE);

        $this->fakeBinary('composer', <<<SH
            if [ "\$1" = create-project ]; then
                mkdir -p "\$3/database"
                cp {$fixture} "\$3/.env"
                cp {$fixture} "\$3/.env.example"
                touch "\$3/database/database.sqlite"
            fi
            exit 0
            SH);

        $healthy = escapeshellarg(json_encode(['State' => 'running', 'Health' => 'healthy']));
        $fail = $failOn === null ? '' : <<<SH
            if [ "\$2" = exec ]; then
                case "\$*" in *{$failOn}*) echo "{$failOn} failed" >&2; exit 1 ;; esac
            fi
            SH;

        $this->fakeDocker($this->dockerLog, <<<SH
            if [ "\$2" = ps ]; then echo {$healthy}; fi
            {$fail}
            exit 0
            SH);
    }

    /**
     * @return array{0:int,1:int}
     */
    private function freePorts(): array
    {
        $ports = [];

        foreach ([1, 2] as $_) {
            $server = stream_socket_server('tcp://0.0.0.0:0');
            $address = stream_socket_get_name($server, false);
            $ports[] = (int) substr($address, strrpos($address, ':') + 1);
            fclose($server);
        }

        return $ports;
    }

    /**
     * @param array<string,mixed> $input
     */
    private function runInit(array $input, int $verbosity = OutputInterface::VERBOSITY_NORMAL): CommandTester
    {
        $tester = new CommandTester((new Application())->find('init'));

        $tester->execute($input, [
            'interactive'               => false,
            'verbosity'                 => $verbosity,
            'capture_stderr_separately' => true,
        ]);

        return $tester;
    }

    /**
     * Docker commands run, in order, excluding the requirement checks.
     *
     * @return list<string>
     */
    private function dockerCalls(): array
    {
        if (! is_file($this->dockerLog)) {
            return [];
        }

        return array_values(array_filter(
            file($this->dockerLog, FILE_IGNORE_NEW_LINES),
            fn (string $line) => ! in_array($line, ['[--version]', '[info]', '[compose][version]'], true)
        ));
    }

    private function assertDirectoryIsEmpty(string $dir): void
    {
        $this->assertSame([], array_values(array_diff(scandir($dir), ['.', '..'])));
    }
}

/**
 * @template T
 *
 * @param list<T> $items
 *
 * @return T|null
 */
function last(array $items): mixed
{
    return $items === [] ? null : $items[array_key_last($items)];
}
