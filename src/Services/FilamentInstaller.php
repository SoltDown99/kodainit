<?php

namespace KodaInit\Services;

class FilamentInstaller
{
    public function __construct(
        private readonly DockerLauncher $docker
    ) {
    }

    public function install(string $projectPath): void
    {
        $this->docker->exec($projectPath, ['composer', 'require', 'filament/filament:^4.0']);

        $this->docker->exec($projectPath, ['php', 'artisan', 'filament:install', '--panels']);
    }
}
