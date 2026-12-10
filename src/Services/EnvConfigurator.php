<?php

namespace KodaInit\Services;

class EnvConfigurator
{
    public function configure(
        string $projectPath,
        int $appPort = 8888,
        int $dbPort = 54320
    ): void {
        $envFile = $projectPath . '/.env';

        $content = file_get_contents($envFile);

        if ($content === false) {
            throw new \RuntimeException("Unable to read {$envFile}");
        }

        $replacements = [

            // PostgreSQL
            'DB_CONNECTION=sqlite'
                => 'DB_CONNECTION=pgsql',

            '# DB_HOST=127.0.0.1'
                => 'DB_HOST=postgres',

            '# DB_PORT=3306'
                => 'DB_PORT=5432',

            '# DB_DATABASE=laravel'
                => 'DB_DATABASE=laravel',

            '# DB_USERNAME=root'
                => 'DB_USERNAME=laravel',

            '# DB_PASSWORD='
                => 'DB_PASSWORD=secret',

            // Evitar dependencias de tablas adicionales
            'CACHE_STORE=database'
                => 'CACHE_STORE=file',

            'SESSION_DRIVER=database'
                => 'SESSION_DRIVER=file',

            'QUEUE_CONNECTION=database'
                => 'QUEUE_CONNECTION=sync',
        ];

        $content = str_replace(
            array_keys($replacements),
            array_values($replacements),
            $content
        );

        // APP_URL must include the host port for generated links to work.
        $content = preg_replace(
            '/^APP_URL=.*$/m',
            "APP_URL=http://localhost:{$appPort}",
            $content
        );

        // Host ports read by docker-compose.yml. Change them here and run
        // `docker compose up -d` to move the project to other ports.
        $content = rtrim($content) . "\n\n"
            . "# Host ports used by docker-compose.yml\n"
            . "APP_PORT={$appPort}\n"
            . "FORWARD_DB_PORT={$dbPort}\n";

        file_put_contents(
            $envFile,
            $content
        );
    }
}