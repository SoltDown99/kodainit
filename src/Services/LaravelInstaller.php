<?php

namespace KodaInit\Services;

class LaravelInstaller
{
    public function __construct(
        private readonly ProcessRunner $runner
    ) {
    }

    public function install(string $projectName, string $workingDir): void
    {
        $this->runner->run(
            ['composer', 'create-project', 'laravel/laravel', $projectName, '^12.0'],
            $workingDir
        );
    }
}
