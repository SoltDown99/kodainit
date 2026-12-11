<?php

namespace KodaInit\Tests;

use PHPUnit\Framework\TestCase as BaseTestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Base test case: temporary directories and fake executables.
 *
 * Fake executables (e.g. a "docker" that only records its arguments) go in
 * a directory put first in PATH, so the code under test runs them instead
 * of the real tools. No test needs Docker, Composer or network access.
 */
abstract class TestCase extends BaseTestCase
{
    /** @var list<string> */
    private array $tempDirs = [];

    private ?string $originalPath = null;

    private ?string $fakeBinDir = null;

    protected function tearDown(): void
    {
        if ($this->originalPath !== null) {
            $this->setPath($this->originalPath);
            $this->originalPath = null;
        }

        (new Filesystem())->remove($this->tempDirs);
        $this->tempDirs = [];
        $this->fakeBinDir = null;

        parent::tearDown();
    }

    protected function makeTempDir(): string
    {
        $dir = sys_get_temp_dir() . '/koda-test-' . bin2hex(random_bytes(6));

        mkdir($dir, 0777, true);

        $this->tempDirs[] = $dir;

        return $dir;
    }

    /**
     * Create an executable named $name, found before the real one in PATH.
     *
     * @param string $body Shell code (POSIX sh) run with the arguments in "$@".
     */
    protected function fakeBinary(string $name, string $body): void
    {
        if ($this->fakeBinDir === null) {
            $this->useFakeBinDir(true);
        }

        $file = $this->fakeBinDir . '/' . $name;

        file_put_contents($file, "#!/bin/sh\n" . $body . "\n");
        chmod($file, 0755);
    }

    /**
     * Fake "docker" that appends one line per call to $logFile, with each
     * argument in brackets: "[compose][exec][-T]...".
     *
     * @param string $extra Shell code run after logging (e.g. to print output or exit).
     */
    protected function fakeDocker(string $logFile, string $extra = 'exit 0'): void
    {
        $log = escapeshellarg($logFile);

        $this->fakeBinary('docker', <<<SH
            printf '[%s]' "\$@" >> {$log}
            printf '\\n' >> {$log}
            {$extra}
            SH);
    }

    /**
     * Restrict PATH to the fake binaries (plus /usr/bin and /bin when
     * $withSystem), so a tool that is not faked is "not installed".
     */
    protected function useFakeBinDir(bool $withSystem): void
    {
        if ($this->fakeBinDir === null) {
            $this->fakeBinDir = $this->makeTempDir();
        }

        if ($this->originalPath === null) {
            $this->originalPath = (string) getenv('PATH');
        }

        $this->setPath($withSystem ? $this->fakeBinDir . ':/usr/bin:/bin' : $this->fakeBinDir);
    }

    /**
     * Symfony Process builds the child environment from getenv(), $_SERVER
     * and $_ENV, so PATH is changed in all three.
     */
    private function setPath(string $path): void
    {
        putenv('PATH=' . $path);
        $_SERVER['PATH'] = $path;

        if (array_key_exists('PATH', $_ENV)) {
            $_ENV['PATH'] = $path;
        }
    }
}
