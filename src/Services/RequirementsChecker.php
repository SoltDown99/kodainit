<?php

namespace KodaInit\Services;

use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Verifies, before anything is created, that the tools Koda Init needs on
 * the host are installed and usable: Composer, the Docker CLI, a running
 * Docker daemon and Docker Compose v2.
 */
class RequirementsChecker
{
    /** Seconds to wait for `docker info`; a stuck daemon must not hang the CLI. */
    private const DOCKER_INFO_TIMEOUT = 20;

    /**
     * Returns the problems found, each as ['problem' => ..., 'hint' => ...].
     * An empty array means every requirement is met.
     *
     * @return list<array{problem:string,hint:string}>
     */
    public function check(): array
    {
        $problems = [];

        if (! $this->commandWorks(['composer', '--version'])) {
            $problems[] = [
                'problem' => 'Composer is not installed or not in your PATH.',
                'hint'    => 'Install it from https://getcomposer.org/download/',
            ];
        }

        if (! $this->commandWorks(['docker', '--version'])) {
            $problems[] = [
                'problem' => 'Docker is not installed or not in your PATH.',
                'hint'    => $this->isWsl()
                    ? 'Install Docker Desktop on Windows and enable WSL integration for this distro (Settings > Resources > WSL Integration).'
                    : 'Install Docker: https://docs.docker.com/get-docker/',
            ];

            // Without the CLI, the daemon and Compose checks would only repeat the same error.
            return $problems;
        }

        $daemonProblem = $this->checkDockerDaemon();

        if ($daemonProblem !== null) {
            $problems[] = $daemonProblem;
        }

        if (! $this->commandWorks(['docker', 'compose', 'version'])) {
            $problems[] = [
                'problem' => 'Docker Compose v2 ("docker compose") is not available.',
                'hint'    => 'Install the Docker Compose plugin: https://docs.docker.com/compose/install/ (the old "docker-compose" v1 is not supported).',
            ];
        }

        return $problems;
    }

    /**
     * @return array{problem:string,hint:string}|null
     */
    private function checkDockerDaemon(): ?array
    {
        $process = new Process(['docker', 'info']);
        $process->setTimeout(self::DOCKER_INFO_TIMEOUT);

        try {
            $process->run();
        } catch (ProcessTimedOutException) {
            return [
                'problem' => sprintf('Docker did not respond within %d seconds.', self::DOCKER_INFO_TIMEOUT),
                'hint'    => 'Docker may still be starting. Wait a moment and try again, or restart Docker.',
            ];
        } catch (Throwable $e) {
            return [
                'problem' => 'Could not run "docker info": ' . $e->getMessage(),
                'hint'    => 'Check that Docker is installed correctly.',
            ];
        }

        if ($process->isSuccessful()) {
            return null;
        }

        $error = strtolower($process->getErrorOutput() . $process->getOutput());

        if (str_contains($error, 'permission denied')) {
            return [
                'problem' => 'Your user is not allowed to use Docker.',
                'hint'    => 'Add it to the docker group and open a new terminal: sudo usermod -aG docker $USER',
            ];
        }

        return [
            'problem' => 'The Docker daemon is not running.',
            'hint'    => $this->dockerStartHint(),
        ];
    }

    private function dockerStartHint(): string
    {
        if ($this->isWsl()) {
            return 'Start Docker Desktop on Windows and check that WSL integration is enabled for this distro.';
        }

        if (PHP_OS_FAMILY === 'Darwin' || PHP_OS_FAMILY === 'Windows') {
            return 'Start Docker Desktop and wait until it says it is running.';
        }

        return 'Start it with: sudo systemctl start docker';
    }

    private function commandWorks(array $command): bool
    {
        $process = new Process($command);
        $process->setTimeout(30);

        try {
            $process->run();
        } catch (Throwable) {
            return false;
        }

        // A missing command exits with 127, so it is not successful either.
        return $process->isSuccessful();
    }

    private function isWsl(): bool
    {
        if (PHP_OS_FAMILY !== 'Linux') {
            return false;
        }

        $version = @file_get_contents('/proc/version');

        return $version !== false && stripos($version, 'microsoft') !== false;
    }
}
