<?php

namespace KodaInit;

use Composer\InstalledVersions;
use Symfony\Component\Console\Application as SymfonyApplication;
use KodaInit\Commands\InitCommand;

class Application extends SymfonyApplication
{
    /**
     * Replaced with the git tag (e.g. "v0.2.0") when the PHAR is built
     * with Box (see box.json, "git-version").
     */
    private const VERSION = '@package_version@';

    /** Name in composer.json, used to find the installed version. */
    private const PACKAGE_NAME = 'soltdown99/koda-init';

    public function __construct()
    {
        parent::__construct(
            'Koda Init',
            self::resolveVersion()
        );

        $this->add(new InitCommand());
    }

    /**
     * - PHAR: the git tag Box wrote into VERSION.
     * - Installed with Composer (composer global require): the installed
     *   package version, e.g. "0.2.1", or "dev-master" for a branch.
     * - Cloned repository: "dev".
     */
    private static function resolveVersion(): string
    {
        // Built by concatenation so Box does not replace this string too.
        $placeholder = '@' . 'package_version' . '@';

        if (self::VERSION !== $placeholder) {
            return ltrim(self::VERSION, 'v');
        }

        $installed = self::installedVersion();

        return $installed !== null ? ltrim($installed, 'v') : 'dev';
    }

    /**
     * Version of this package when it is a dependency of another Composer
     * project; null when running from a clone (it is the root package).
     */
    private static function installedVersion(): ?string
    {
        if (! class_exists(InstalledVersions::class)
            || ! InstalledVersions::isInstalled(self::PACKAGE_NAME, false)
            || InstalledVersions::getRootPackage()['name'] === self::PACKAGE_NAME) {
            return null;
        }

        return InstalledVersions::getPrettyVersion(self::PACKAGE_NAME);
    }
}
