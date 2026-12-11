<?php

namespace KodaInit\Tests\Services;

use KodaInit\Services\ProcessRunner;
use KodaInit\Tests\TestCase;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\ConsoleSectionOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Output\StreamOutput;
use Symfony\Component\Process\Exception\ProcessFailedException;

final class ProcessRunnerTest extends TestCase
{
    public function testRunStreamsTheOutputVerbatim(): void
    {
        $output = new BufferedOutput(decorated: true);

        // Console tags written by the command (Composer prints "<info>"
        // literally in some messages) must not be interpreted.
        (new ProcessRunner($output))->run(['sh', '-c', 'printf "<info>done</info>\n"']);

        $this->assertSame("<info>done</info>\n", $output->fetch());
    }

    public function testRunSendsStderrToTheErrorOutput(): void
    {
        $stdout = $this->memoryStream();
        $stderr = $this->memoryStream();

        $console = new SplitConsoleOutput($stdout, new StreamOutput($stderr));

        (new ProcessRunner($console))->run(['sh', '-c', 'echo out; echo err >&2']);

        $this->assertSame("out\n", $this->contents($stdout));
        $this->assertSame("err\n", $this->contents($stderr));
    }

    public function testRunPrintsNothingWhenQuiet(): void
    {
        $output = new BufferedOutput(OutputInterface::VERBOSITY_QUIET);

        (new ProcessRunner($output))->run(['sh', '-c', 'echo out; echo err >&2']);

        $this->assertSame('', $output->fetch());
    }

    public function testRunUsesTheWorkingDirectoryAndEnvironment(): void
    {
        $dir = $this->makeTempDir();
        $output = new BufferedOutput();

        (new ProcessRunner($output))->run(['sh', '-c', 'pwd; echo "$KODA_TEST"'], $dir, ['KODA_TEST' => 'hello']);

        $this->assertSame(realpath($dir) . "\nhello\n", $output->fetch());
    }

    public function testRunInheritsTheParentEnvironment(): void
    {
        $output = new BufferedOutput();

        (new ProcessRunner($output))->run(['sh', '-c', 'echo "$PATH"'], null, ['KODA_TEST' => 'x']);

        $this->assertSame(getenv('PATH') . "\n", $output->fetch());
    }

    public function testRunThrowsWhenTheCommandFails(): void
    {
        $this->expectException(ProcessFailedException::class);

        (new ProcessRunner(new BufferedOutput()))->run(['sh', '-c', 'exit 4']);
    }

    public function testCaptureReturnsTheOutputWithoutPrintingIt(): void
    {
        $output = new BufferedOutput();

        $process = (new ProcessRunner($output))->capture(['sh', '-c', 'echo captured']);

        $this->assertTrue($process->isSuccessful());
        $this->assertSame("captured\n", $process->getOutput());
        $this->assertSame('', $output->fetch());
    }

    public function testCaptureNeverThrows(): void
    {
        $runner = new ProcessRunner(new BufferedOutput());

        $this->assertFalse($runner->capture(['sh', '-c', 'exit 4'])->isSuccessful());
        $this->assertFalse($runner->capture(['koda-command-that-does-not-exist'])->isSuccessful());
        $this->assertFalse($runner->capture(['sh', '-c', 'sleep 5'], null, 0.2)->isSuccessful());
    }

    /**
     * @return resource
     */
    private function memoryStream()
    {
        return fopen('php://memory', 'w+');
    }

    /**
     * @param resource $stream
     */
    private function contents($stream): string
    {
        rewind($stream);

        return stream_get_contents($stream);
    }
}

/**
 * Console output writing stdout and stderr to separate streams, like the
 * real ConsoleOutput does with STDOUT and STDERR.
 */
final class SplitConsoleOutput extends StreamOutput implements ConsoleOutputInterface
{
    /**
     * @param resource $stream
     */
    public function __construct($stream, private OutputInterface $errorOutput)
    {
        parent::__construct($stream);
    }

    public function getErrorOutput(): OutputInterface
    {
        return $this->errorOutput;
    }

    public function setErrorOutput(OutputInterface $error): void
    {
        $this->errorOutput = $error;
    }

    public function section(): ConsoleSectionOutput
    {
        throw new \LogicException('Not supported.');
    }
}
