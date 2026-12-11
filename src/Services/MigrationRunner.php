<?php

namespace KodaInit\Services;

class MigrationRunner
{
    public function __construct(
        private readonly DockerLauncher $docker
    ) {
    }

    public function migrate(string $projectPath): void
    {
        $this->docker->exec($projectPath, ['php', 'artisan', 'migrate', '--force']);
    }
}
