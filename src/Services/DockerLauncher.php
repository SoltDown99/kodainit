<?php

namespace KodaInit\Services;

use Symfony\Component\Process\Process;

class DockerLauncher
{
    public function checkDocker(): void
    {
        $process = new Process([
            'docker',
            '--version'
        ]);

        $process->mustRun();
    }

    public function build(string $projectPath): void
    {
        $process = new Process([
            'docker',
            'compose',
            'build'
        ], $projectPath);

        $process->setTimeout(null);

        $process->mustRun(function ($type, $buffer) {
            echo $buffer;
        });
    }

    public function up(string $projectPath): void
    {
        $process = new Process([
            'docker',
            'compose',
            'up',
            '-d'
        ], $projectPath);

        $process->setTimeout(null);

        $process->mustRun(function ($type, $buffer) {
            echo $buffer;
        });
    }

    /**
     * Stop and remove the project's containers, networks, volumes and
     * locally built images. Used to roll back a failed project creation,
     * so it never throws: returns whether the command succeeded.
     */
    public function down(string $projectPath): bool
    {
        $process = new Process([
            'docker',
            'compose',
            'down',
            '--volumes',
            '--remove-orphans',
            '--rmi',
            'local',
        ], $projectPath);

        $process->setTimeout(120);

        try {
            $process->run();
        } catch (\Throwable) {
            return false;
        }

        return $process->isSuccessful();
    }

    public function waitForDatabase(
        string $projectPath,
        int $timeout = 60
    ): void {

        $start = time();

        while (true) {

            $process = new Process([
                'docker',
                'compose',
                'ps',
                '--status',
                'running',
                '--format',
                'json',
                'postgres',
            ], $projectPath);

            $process->run();

            $health = $this->parseHealth($process->getOutput());

            if ($health === 'healthy') {
                return;
            }

            if ((time() - $start) >= $timeout) {
                throw new \RuntimeException(
                    sprintf(
                        'PostgreSQL did not become healthy in time (last status: %s).',
                        $health ?? 'unknown'
                    )
                );
            }

            sleep(2);
        }
    }

    public function waitForApp(
        string $projectPath,
        int $timeout = 60
    ): void {

        $start = time();

        while (true) {

            $process = new Process([
                'docker',
                'compose',
                'ps',
                '--status',
                'running',
                '--format',
                'json',
                'app',
            ], $projectPath);

            $process->run();

            $output = trim($process->getOutput());

            if ($output !== '') {
                return;
            }

            if ((time() - $start) >= $timeout) {
                throw new \RuntimeException(
                    'Application container did not start.'
                );
            }

            sleep(2);
        }
    }

    /**
     * Extract the "Health" field from `docker compose ps --format json`.
     *
     * Docker Compose < 2.21 prints a JSON array; newer versions print one
     * JSON object per line. Both formats are supported. Returns null when
     * no container is listed or the output cannot be parsed.
     */
    private function parseHealth(string $output): ?string
    {
        $output = trim($output);

        if ($output === '') {
            return null;
        }

        $decoded = json_decode($output, true);

        if (is_array($decoded) && array_is_list($decoded)) {
            $containers = $decoded;
        } elseif (is_array($decoded)) {
            $containers = [$decoded];
        } else {
            $containers = array_map(
                fn (string $line) => json_decode($line, true),
                preg_split('/\R/', $output)
            );
        }

        foreach ($containers as $container) {
            if (is_array($container) && isset($container['Health'])) {
                return (string) $container['Health'];
            }
        }

        return null;
    }
}