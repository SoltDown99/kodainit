<?php

namespace KodaInit\Services;

class DockerLauncher
{
    /** Service name of the PHP container in docker-compose.yml. */
    private const APP_SERVICE = 'app';

    /** User commands run as inside the app container (aligned with the host user). */
    private const APP_USER = 'www-data';

    public function __construct(
        private readonly ProcessRunner $runner
    ) {
    }

    public function build(string $projectPath): void
    {
        $this->compose($projectPath, ['build']);
    }

    public function up(string $projectPath): void
    {
        $this->compose($projectPath, ['up', '-d']);
    }

    /**
     * Run a command inside the app container as www-data, so files it
     * creates belong to the host user.
     *
     * $env values are passed as "-e NAME" without the value: Compose takes
     * it from its own environment, so values (e.g. passwords) never appear
     * on the command line or in `ps`.
     *
     * @param list<string>         $command
     * @param array<string,string> $env
     */
    public function exec(string $projectPath, array $command, array $env = []): void
    {
        $envFlags = [];

        foreach (array_keys($env) as $name) {
            $envFlags[] = '-e';
            $envFlags[] = $name;
        }

        $this->runner->run(
            [
                'docker', 'compose', 'exec',
                '-T',
                '--user', self::APP_USER,
                ...$envFlags,
                self::APP_SERVICE,
                ...$command,
            ],
            $projectPath,
            $env
        );
    }

    /**
     * Stop and remove the project's containers, networks, volumes and
     * locally built images. Used to roll back a failed project creation,
     * so it never throws: returns whether the command succeeded.
     */
    public function down(string $projectPath): bool
    {
        return $this->runner->capture(
            ['docker', 'compose', 'down', '--volumes', '--remove-orphans', '--rmi', 'local'],
            $projectPath,
            120
        )->isSuccessful();
    }

    public function waitForDatabase(
        string $projectPath,
        int $timeout = 60
    ): void {

        $start = time();

        while (true) {

            $health = $this->parseHealth(
                $this->serviceStatus($projectPath, 'postgres')
            );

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

            if (trim($this->serviceStatus($projectPath, self::APP_SERVICE)) !== '') {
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
     * @param list<string> $arguments
     */
    private function compose(string $projectPath, array $arguments): void
    {
        $this->runner->run(['docker', 'compose', ...$arguments], $projectPath);
    }

    /**
     * JSON from `docker compose ps` for a running service, or '' if it is
     * not running.
     */
    private function serviceStatus(string $projectPath, string $service): string
    {
        return $this->runner->capture(
            ['docker', 'compose', 'ps', '--status', 'running', '--format', 'json', $service],
            $projectPath
        )->getOutput();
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