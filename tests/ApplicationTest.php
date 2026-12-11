<?php

namespace KodaInit\Tests;

use KodaInit\Application;
use PHPUnit\Framework\TestCase;

final class ApplicationTest extends TestCase
{
    public function testReportsDevVersionWhenRunFromAClone(): void
    {
        // The PHAR gets the git tag from Box, and a Composer installation
        // the installed version; a clone (root package) is "dev".
        $this->assertSame('dev', (new Application())->getVersion());
    }

    public function testRegistersTheInitCommand(): void
    {
        $this->assertTrue((new Application())->has('init'));
    }
}
