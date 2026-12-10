<?php

namespace KodaInit;

use Symfony\Component\Console\Application as SymfonyApplication;
use KodaInit\Commands\InitCommand;

class Application extends SymfonyApplication
{
    /**
     * Replaced with the git tag (e.g. "v0.2.0") when the PHAR is built
     * with Box (see box.json, "git-version").
     */
    private const VERSION = '@package_version@';

    public function __construct()
    {
        parent::__construct(
            'Koda Init',
            self::resolveVersion()
        );

        $this->add(new InitCommand());
    }

    private static function resolveVersion(): string
    {
        // Built by concatenation so Box does not replace this string too.
        $placeholder = '@' . 'package_version' . '@';

        return self::VERSION === $placeholder ? 'dev' : ltrim(self::VERSION, 'v');
    }
}
