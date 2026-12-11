<?php

namespace KodaInit\Tests\Services;

use KodaInit\Services\RequirementsChecker;
use KodaInit\Tests\TestCase;

/**
 * PATH only contains fake tools here, so a tool that is not faked is
 * "not installed".
 */
final class RequirementsCheckerTest extends TestCase
{
    public function testPassesWhenEverythingIsAvailable(): void
    {
        $this->fakeComposer();
        $this->fakeDockerWith();

        $this->assertSame([], $this->check());
    }

    public function testReportsMissingComposer(): void
    {
        $this->fakeDockerWith();

        $this->assertSame(['Composer is not installed or not in your PATH.'], $this->problems());
    }

    public function testReportsMissingDockerOnlyOnce(): void
    {
        $this->fakeComposer();
        $this->useFakeBinDir(false);

        // Without the CLI, the daemon and Compose checks are skipped.
        $this->assertSame(['Docker is not installed or not in your PATH.'], $this->problems());
    }

    public function testReportsAStoppedDaemon(): void
    {
        $this->fakeComposer();
        $this->fakeDockerWith(info: 'echo "Cannot connect to the Docker daemon at unix:///var/run/docker.sock." >&2; exit 1');

        $this->assertSame(['The Docker daemon is not running.'], $this->problems());
    }

    public function testReportsMissingDockerGroupPermission(): void
    {
        $this->fakeComposer();
        $this->fakeDockerWith(info: 'echo "permission denied while trying to connect to the Docker daemon socket" >&2; exit 1');

        $problems = $this->check();

        $this->assertSame('Your user is not allowed to use Docker.', $problems[0]['problem']);
        $this->assertStringContainsString('usermod -aG docker', $problems[0]['hint']);
    }

    public function testReportsMissingComposeV2(): void
    {
        $this->fakeComposer();
        $this->fakeDockerWith(compose: 'echo "docker: \'compose\' is not a docker command." >&2; exit 1');

        $this->assertSame(['Docker Compose v2 ("docker compose") is not available.'], $this->problems());
    }

    public function testEveryProblemHasAHint(): void
    {
        $this->useFakeBinDir(false);

        $problems = $this->check();

        $this->assertCount(2, $problems);

        foreach ($problems as $problem) {
            $this->assertNotSame('', $problem['hint']);
        }
    }

    private function fakeComposer(): void
    {
        $this->fakeBinary('composer', 'exit 0');
        $this->useFakeBinDir(false);
    }

    private function fakeDockerWith(string $info = 'exit 0', string $compose = 'exit 0'): void
    {
        $this->fakeBinary('docker', <<<SH
            case "\$1" in
                info) {$info} ;;
                compose) {$compose} ;;
                *) exit 0 ;;
            esac
            SH);
        $this->useFakeBinDir(false);
    }

    /**
     * @return list<array{problem:string,hint:string}>
     */
    private function check(): array
    {
        return (new RequirementsChecker())->check();
    }

    /**
     * @return list<string>
     */
    private function problems(): array
    {
        return array_column($this->check(), 'problem');
    }
}
