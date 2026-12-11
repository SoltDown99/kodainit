<?php

namespace KodaInit\Tests\Services;

use KodaInit\Services\EnvConfigurator;
use KodaInit\Tests\TestCase;
use RuntimeException;

/**
 * Runs against the real .env.example of laravel/laravel 12
 * (tests/Fixtures/laravel-12.env.example), which is also what
 * `composer create-project` copies to .env.
 */
final class EnvConfiguratorTest extends TestCase
{
    private const FIXTURE = __DIR__ . '/../Fixtures/laravel-12.env.example';

    private string $projectPath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->projectPath = $this->makeTempDir();

        copy(self::FIXTURE, $this->projectPath . '/.env');
        copy(self::FIXTURE, $this->projectPath . '/.env.example');

        mkdir($this->projectPath . '/database');
        touch($this->projectPath . '/database/database.sqlite');
    }

    public function testConfiguresPostgresAndTheApp(): void
    {
        (new EnvConfigurator())->configure($this->projectPath, 'blog', 8890, 54321);

        $env = $this->readEnv('.env');

        $expected = [
            'APP_NAME'         => 'blog',
            'APP_URL'          => 'http://localhost:8890',
            'DB_CONNECTION'    => 'pgsql',
            'DB_HOST'          => 'postgres',
            'DB_PORT'          => '5432',
            'DB_DATABASE'      => 'laravel',
            'DB_USERNAME'      => 'laravel',
            'DB_PASSWORD'      => 'secret',
            'SESSION_DRIVER'   => 'file',
            'QUEUE_CONNECTION' => 'sync',
            'CACHE_STORE'      => 'file',
            'APP_PORT'         => '8890',
            'FORWARD_DB_PORT'  => '54321',
        ];

        foreach ($expected as $key => $value) {
            $this->assertSame($value, $env[$key] ?? null, "Wrong value for {$key}");
        }
    }

    public function testUncommentsTheDatabaseLinesInPlace(): void
    {
        (new EnvConfigurator())->configure($this->projectPath, 'blog');

        $content = file_get_contents($this->projectPath . '/.env');

        // Laravel 12 ships "# DB_HOST=127.0.0.1" etc. right below
        // DB_CONNECTION: they must be replaced there, not appended.
        $this->assertStringNotContainsString('# DB_', $content);
        $this->assertStringContainsString(
            "DB_CONNECTION=pgsql\nDB_HOST=postgres\nDB_PORT=5432\nDB_DATABASE=laravel\nDB_USERNAME=laravel\nDB_PASSWORD=secret\n",
            $content
        );
    }

    public function testEachVariableIsDefinedOnce(): void
    {
        (new EnvConfigurator())->configure($this->projectPath, 'blog');

        $keys = $this->activeKeys(file_get_contents($this->projectPath . '/.env'));

        $this->assertSame(
            [],
            array_keys(array_filter(array_count_values($keys), fn (int $count) => $count > 1))
        );
    }

    public function testAppendsTheHostPortsUnderAHeader(): void
    {
        (new EnvConfigurator())->configure($this->projectPath, 'blog', 8888, 54320);

        $this->assertStringEndsWith(
            "\n\n# Host ports used by docker-compose.yml\nAPP_PORT=8888\nFORWARD_DB_PORT=54320\n",
            file_get_contents($this->projectPath . '/.env')
        );
    }

    public function testLeavesUnrelatedLinesUntouched(): void
    {
        $before = file(self::FIXTURE, FILE_IGNORE_NEW_LINES);

        (new EnvConfigurator())->configure($this->projectPath, 'blog');

        $after = file($this->projectPath . '/.env', FILE_IGNORE_NEW_LINES);

        $changedKeys = [
            'APP_NAME', 'APP_URL', 'DB_CONNECTION', 'DB_HOST', 'DB_PORT', 'DB_DATABASE',
            'DB_USERNAME', 'DB_PASSWORD', 'SESSION_DRIVER', 'QUEUE_CONNECTION', 'CACHE_STORE',
        ];

        $unrelated = array_filter(
            $before,
            fn (string $line) => ! preg_match('/^#?\s*(' . implode('|', $changedKeys) . ')=/', $line)
        );

        foreach ($unrelated as $line) {
            $this->assertContains($line, $after);
        }

        $this->assertContains('MAIL_FROM_NAME="${APP_NAME}"', $after);
        $this->assertContains('# CACHE_PREFIX=', $after);
    }

    public function testAlsoConfiguresEnvExample(): void
    {
        (new EnvConfigurator())->configure($this->projectPath, 'blog', 8890, 54321);

        $this->assertFileEquals($this->projectPath . '/.env', $this->projectPath . '/.env.example');
    }

    public function testWorksWithoutEnvExample(): void
    {
        unlink($this->projectPath . '/.env.example');

        (new EnvConfigurator())->configure($this->projectPath, 'blog');

        $this->assertFileDoesNotExist($this->projectPath . '/.env.example');
        $this->assertSame('pgsql', $this->readEnv('.env')['DB_CONNECTION']);
    }

    public function testRemovesTheUnusedSqliteDatabase(): void
    {
        (new EnvConfigurator())->configure($this->projectPath, 'blog');

        $this->assertFileDoesNotExist($this->projectPath . '/database/database.sqlite');
    }

    public function testIsIdempotent(): void
    {
        $configurator = new EnvConfigurator();

        $configurator->configure($this->projectPath, 'blog', 8890, 54321);
        $first = file_get_contents($this->projectPath . '/.env');

        $configurator->configure($this->projectPath, 'blog', 8890, 54321);

        $this->assertSame($first, file_get_contents($this->projectPath . '/.env'));
    }

    public function testAppendsVariablesMissingFromTheFile(): void
    {
        file_put_contents($this->projectPath . '/.env', "APP_KEY=base64:abc\n");

        (new EnvConfigurator())->configure($this->projectPath, 'blog');

        $content = file_get_contents($this->projectPath . '/.env');

        $this->assertStringStartsWith("APP_KEY=base64:abc\n\n# Added by Koda Init\nAPP_NAME=blog\n", $content);
        $this->assertSame('postgres', $this->readEnv('.env')['DB_HOST']);
    }

    public function testFailsWhenEnvIsMissing(): void
    {
        unlink($this->projectPath . '/.env');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('.env was not found');

        (new EnvConfigurator())->configure($this->projectPath, 'blog');
    }

    /**
     * Active (uncommented) variables of a .env file of the project.
     *
     * @return array<string,string>
     */
    private function readEnv(string $file): array
    {
        $env = [];

        foreach (file($this->projectPath . '/' . $file, FILE_IGNORE_NEW_LINES) as $line) {
            if (preg_match('/^([A-Z0-9_]+)=(.*)$/', $line, $matches)) {
                $env[$matches[1]] = $matches[2];
            }
        }

        return $env;
    }

    /**
     * @return list<string>
     */
    private function activeKeys(string $content): array
    {
        preg_match_all('/^([A-Z0-9_]+)=/m', $content, $matches);

        return $matches[1];
    }
}
