<?php

namespace KodaInit\Tests\Services;

use KodaInit\Services\DockerGenerator;
use KodaInit\Tests\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

final class DockerGeneratorTest extends TestCase
{
    private const GENERATED_FILES = [
        'docker-compose.yml',
        '.dockerignore',
        'docker/php/Dockerfile',
        'docker/php/entrypoint.sh',
        'docker/nginx/default.conf',
    ];

    private string $projectPath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->projectPath = $this->makeTempDir();

        (new DockerGenerator())->generate($this->projectPath, 8890, 54321);
    }

    public function testGeneratesEveryFile(): void
    {
        foreach (self::GENERATED_FILES as $file) {
            $this->assertFileExists($this->projectPath . '/' . $file);
        }
    }

    public function testReplacesEveryPlaceholder(): void
    {
        foreach (self::GENERATED_FILES as $file) {
            $this->assertDoesNotMatchRegularExpression(
                '/\{\{[A-Z_]+\}\}/',
                file_get_contents($this->projectPath . '/' . $file),
                "{$file} still contains a placeholder"
            );
        }
    }

    public function testPublishesTheChosenPorts(): void
    {
        $compose = $this->read('docker-compose.yml');

        // Overridable from .env (APP_PORT / FORWARD_DB_PORT), with the
        // chosen ports as defaults.
        $this->assertStringContainsString('"${APP_PORT:-8890}:80"', $compose);
        $this->assertStringContainsString('"${FORWARD_DB_PORT:-54321}:5432"', $compose);
    }

    public function testAlignsTheContainerUserWithTheHostUser(): void
    {
        $uid = function_exists('posix_getuid') ? posix_getuid() : 1000;
        $gid = function_exists('posix_getgid') ? posix_getgid() : 1000;

        $compose = $this->read('docker-compose.yml');

        $this->assertStringContainsString("UID: {$uid}\n", $compose);
        $this->assertStringContainsString("GID: {$gid}\n", $compose);
    }

    public function testUsesUnixLineEndings(): void
    {
        // A CRLF in entrypoint.sh breaks the shebang inside the container.
        foreach (self::GENERATED_FILES as $file) {
            $this->assertStringNotContainsString("\r", $this->read($file), "{$file} has CR characters");
        }
    }

    public function testMakesTheEntrypointExecutable(): void
    {
        $this->assertTrue(is_executable($this->projectPath . '/docker/php/entrypoint.sh'));
    }

    public function testWaitsForAHealthyDatabase(): void
    {
        $compose = $this->read('docker-compose.yml');

        $this->assertMatchesRegularExpression(
            '/depends_on:\s*\n\s*postgres:\s*\n\s*condition: service_healthy/',
            $compose
        );
        $this->assertStringContainsString('pg_isready -U laravel', $compose);
    }

    public function testUsesPinnedImages(): void
    {
        $this->assertMatchesRegularExpression('/^FROM php:8\.4-fpm-[a-z]+$/m', $this->read('docker/php/Dockerfile'));
        $this->assertMatchesRegularExpression('/image: nginx:\d+\.\d+-alpine/', $this->read('docker-compose.yml'));
        $this->assertMatchesRegularExpression('/image: postgres:17-[a-z]+/', $this->read('docker-compose.yml'));
    }

    public function testComposeFileIsValid(): void
    {
        if ((new ExecutableFinder())->find('docker') === null) {
            $this->markTestSkipped('Docker is not installed.');
        }

        // `docker compose config` only parses and validates the file: it
        // does not need a running Docker daemon.
        $process = new Process(['docker', 'compose', 'config', '--quiet'], $this->projectPath);
        $process->run();

        if (str_contains($process->getErrorOutput(), "'compose' is not a docker command")) {
            $this->markTestSkipped('Docker Compose v2 is not installed.');
        }

        $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());
    }

    private function read(string $file): string
    {
        return file_get_contents($this->projectPath . '/' . $file);
    }
}
