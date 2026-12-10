<?php

namespace KodaInit\Services;

use RuntimeException;

/**
 * Adapts the fresh Laravel project's .env (and .env.example) to the Docker
 * stack: PostgreSQL connection, app URL and host ports.
 *
 * Variables are set by name, not by matching exact default lines, so the
 * result does not depend on the defaults of a given Laravel release:
 *  - an active line (KEY=...) is replaced,
 *  - otherwise a commented one (# KEY=...) is uncommented and replaced,
 *  - otherwise the variable is appended.
 */
class EnvConfigurator
{
    public function configure(
        string $projectPath,
        string $projectName,
        int $appPort = 8888,
        int $dbPort = 54320
    ): void {

        $envFile = $projectPath . '/.env';

        if (! is_file($envFile)) {
            throw new RuntimeException(
                "{$envFile} was not found. \"composer create-project\" may not have finished correctly."
            );
        }

        $this->configureFile($envFile, $projectName, $appPort, $dbPort);

        // Keep .env.example in sync so a fresh clone of the generated
        // project gets the same Docker/PostgreSQL configuration.
        $exampleFile = $projectPath . '/.env.example';

        if (is_file($exampleFile)) {
            $this->configureFile($exampleFile, $projectName, $appPort, $dbPort);
        }

        // Laravel creates and migrates an SQLite database on create-project.
        // The project uses PostgreSQL, so that file is unused.
        $sqliteFile = $projectPath . '/database/database.sqlite';

        if (is_file($sqliteFile)) {
            @unlink($sqliteFile);
        }
    }

    private function configureFile(
        string $file,
        string $projectName,
        int $appPort,
        int $dbPort
    ): void {

        $content = file_get_contents($file);

        if ($content === false) {
            throw new RuntimeException("Unable to read {$file}");
        }

        $content = $this->setVariables($content, [
            'APP_NAME' => $projectName,
            // Must include the host port for generated links to work.
            'APP_URL' => "http://localhost:{$appPort}",

            // PostgreSQL container (see docker-compose.yml).
            'DB_CONNECTION' => 'pgsql',
            'DB_HOST'       => 'postgres',
            'DB_PORT'       => '5432',
            'DB_DATABASE'   => 'laravel',
            'DB_USERNAME'   => 'laravel',
            'DB_PASSWORD'   => 'secret',

            // Avoid depending on extra database tables.
            'SESSION_DRIVER'   => 'file',
            'QUEUE_CONNECTION' => 'sync',
            'CACHE_STORE'      => 'file',
        ], 'Added by Koda Init');

        // Host ports read by docker-compose.yml. Change them here and run
        // `docker compose up -d` to move the project to other ports.
        $content = $this->setVariables($content, [
            'APP_PORT'        => (string) $appPort,
            'FORWARD_DB_PORT' => (string) $dbPort,
        ], 'Host ports used by docker-compose.yml');

        if (file_put_contents($file, $content) === false) {
            throw new RuntimeException("Unable to write {$file}");
        }
    }

    /**
     * Set each variable in the .env content, appending the ones that are
     * not present under a "# $header" comment.
     *
     * @param array<string,string> $variables
     */
    private function setVariables(string $content, array $variables, string $header): string
    {
        $lines = explode("\n", $content);

        $missing = [];

        foreach ($variables as $key => $value) {

            $index = $this->findLine($lines, $key, commented: false)
                ?? $this->findLine($lines, $key, commented: true);

            if ($index === null) {
                $missing[] = "{$key}={$value}";

                continue;
            }

            $lines[$index] = "{$key}={$value}";
        }

        $content = implode("\n", $lines);

        if ($missing !== []) {
            $content = rtrim($content, "\n") . "\n\n"
                . "# {$header}\n"
                . implode("\n", $missing);
        }

        return rtrim($content, "\n") . "\n";
    }

    /**
     * Index of the first line defining $key (active, or commented out with
     * "#"), or null if there is none.
     *
     * @param string[] $lines
     */
    private function findLine(array $lines, string $key, bool $commented): ?int
    {
        $pattern = $commented
            ? '/^\s*#\s*' . preg_quote($key, '/') . '\s*=/'
            : '/^\s*' . preg_quote($key, '/') . '\s*=/';

        foreach ($lines as $index => $line) {
            if (preg_match($pattern, $line)) {
                return $index;
            }
        }

        return null;
    }
}
