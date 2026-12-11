<?php

namespace KodaInit\Services;

use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Runs external commands (composer, docker) for the services.
 *
 * Their output goes through the console output instead of being echoed,
 * so it respects --quiet / --silent, and stderr goes to stderr.
 */
class ProcessRunner
{
    public function __construct(
        private readonly OutputInterface $output
    ) {
    }

    /**
     * Run a command, streaming its output, and throw if it fails.
     *
     * @param list<string>          $command
     * @param array<string,string>  $env     Extra environment variables (added to the current ones).
     *
     * @throws \Symfony\Component\Process\Exception\ProcessFailedException
     */
    public function run(
        array $command,
        ?string $workingDir = null,
        array $env = [],
        ?float $timeout = null
    ): Process {

        $process = new Process($command, $workingDir, $env === [] ? null : $env, null, $timeout);

        $process->mustRun($this->outputStreamer());

        return $process;
    }

    /**
     * Run a command silently and never throw: for status checks and
     * cleanup. Check the result with isSuccessful() / getOutput().
     *
     * @param list<string> $command
     */
    public function capture(
        array $command,
        ?string $workingDir = null,
        ?float $timeout = 60
    ): Process {

        $process = new Process($command, $workingDir, null, null, $timeout);

        try {
            $process->run();
        } catch (Throwable) {
            // Timed out or could not start: isSuccessful() is false.
        }

        return $process;
    }

    /**
     * Callback that forwards the command's output to the console, or null
     * when the console is quiet.
     */
    private function outputStreamer(): ?callable
    {
        if ($this->output->isQuiet()) {
            return null;
        }

        $stdout = $this->output;

        $stderr = $this->output instanceof ConsoleOutputInterface
            ? $this->output->getErrorOutput()
            : $this->output;

        return static function (string $type, string $buffer) use ($stdout, $stderr): void {
            // OUTPUT_RAW: print as is, without interpreting "<tags>" that
            // composer or docker may print.
            ($type === Process::ERR ? $stderr : $stdout)
                ->write($buffer, false, OutputInterface::OUTPUT_RAW);
        };
    }
}
