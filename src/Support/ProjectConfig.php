<?php

namespace KodaInit\Support;

/**
 * Everything needed to create one project, resolved from the command
 * arguments, options and (with --interactive) the user's answers.
 */
final readonly class ProjectConfig
{
    public function __construct(
        public string $name,
        /** Absolute path of the project directory (it does not exist yet). */
        public string $path,
        public int $appPort,
        public int $dbPort,
        public string $adminName,
        public string $adminEmail,
        #[\SensitiveParameter]
        public string $adminPassword,
    ) {
    }

    /** Directory the project is created in (where `composer create-project` runs). */
    public function parentDirectory(): string
    {
        return dirname($this->path);
    }
}
