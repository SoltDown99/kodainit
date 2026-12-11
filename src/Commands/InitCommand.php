<?php

namespace KodaInit\Commands;

use Throwable;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Command\SignalableCommandInterface;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\Question;
use Symfony\Component\Console\Terminal;
use Symfony\Component\Filesystem\Filesystem;
use KodaInit\Services\LaravelInstaller;
use KodaInit\Services\DockerGenerator;
use KodaInit\Services\EnvConfigurator;
use KodaInit\Services\DockerLauncher;
use KodaInit\Services\MigrationRunner;
use KodaInit\Services\FilamentInstaller;
use KodaInit\Services\AdminUserCreator;
use KodaInit\Services\PortChecker;
use KodaInit\Services\ProcessRunner;
use KodaInit\Services\RequirementsChecker;
use KodaInit\Support\ProjectName;

class InitCommand extends Command implements SignalableCommandInterface
{
    /** Exit code conventionally used when a process is interrupted by SIGINT (128 + 2). */
    private const EXIT_INTERRUPTED = 130;

    private const DEFAULT_APP_PORT = 8888;

    /**
     * Host port PostgreSQL is published on. Deliberately not 5432, so it does
     * not clash with a local PostgreSQL or with other Docker projects.
     */
    private const DEFAULT_DB_PORT = 54320;

    private const DEFAULT_ADMIN_NAME = 'Administrator';

    private const DEFAULT_ADMIN_EMAIL = 'admin@koda.local';

    private const DEFAULT_ADMIN_PASSWORD = 'password';

    /**
     * State shared with handleSignal(), which runs outside execute()'s
     * call flow when the user presses Ctrl+C.
     */
    private ?string $projectPath = null;

    private ?string $projectName = null;

    private ?DockerLauncher $dockerLauncher = null;

    private ?OutputInterface $output = null;

    private bool $keepOnFailure = false;

    /** True once the project directory may have been created on disk. */
    private bool $creationStarted = false;

    /** True while a rollback is running, to handle a second Ctrl+C. */
    private bool $rollingBack = false;

    protected function configure(): void
    {
        $this
            ->setName('init')
            ->setDescription(
                'Create a new Laravel project with Docker, PostgreSQL and Filament'
            )
            ->addArgument(
                'name',
                InputArgument::REQUIRED,
                'Project name'
            )
            ->addOption(
                'interactive',
                'i',
                InputOption::VALUE_NONE,
                'Ask for project configuration (ports, admin credentials) before creating the project'
            )
            ->addOption(
                'port',
                'p',
                InputOption::VALUE_REQUIRED,
                sprintf('Host port for the application (default: %d, or the next free one)', self::DEFAULT_APP_PORT)
            )
            ->addOption(
                'db-port',
                null,
                InputOption::VALUE_REQUIRED,
                sprintf('Host port for PostgreSQL (default: %d, or the next free one)', self::DEFAULT_DB_PORT)
            )
            ->addOption(
                'keep-on-failure',
                null,
                InputOption::VALUE_NONE,
                'Do not remove the project directory and containers if creation fails (useful for debugging)'
            );
    }

    protected function execute(
        InputInterface $input,
        OutputInterface $output
    ): int {

        $name = (string) $input->getArgument('name');

        $nameError = ProjectName::validate($name);

        if ($nameError !== null) {

            $this->writeError($output, "<error>Invalid project name '{$name}': {$nameError}</error>");

            $suggestion = ProjectName::suggest($name);

            if ($suggestion !== null) {
                $this->writeError($output, "<comment>Did you mean:</comment> {$suggestion}");
            }

            return Command::INVALID;
        }

        $workingDir  = getcwd();
        $projectPath = $workingDir . DIRECTORY_SEPARATOR . $name;

        if (is_dir($projectPath)) {

            $this->writeError($output,
                "<error>Directory '{$projectPath}' already exists.</error>"
            );

            return Command::FAILURE;
        }

        // Check the tools before asking anything, so a stopped Docker does
        // not make the user answer every question just to fail afterwards.
        if (! $this->checkRequirements($output)) {
            return Command::FAILURE;
        }

        $config = $this->resolveConfiguration($input, $output);

        if ($config === null) {
            return Command::FAILURE;
        }

        [
            'appPort'       => $appPort,
            'dbPort'        => $dbPort,
            'adminName'     => $adminName,
            'adminEmail'    => $adminEmail,
            'adminPassword' => $adminPassword,
        ] = $config;

        // Commands run through the runner, so their output follows the
        // console verbosity (-q / --silent hide it).
        $runner = new ProcessRunner($output);

        $dockerLauncher = new DockerLauncher($runner);

        $this->projectPath    = $projectPath;
        $this->projectName    = $name;
        $this->dockerLauncher = $dockerLauncher;
        $this->output         = $output;
        $this->keepOnFailure  = (bool) $input->getOption('keep-on-failure');

        try {

            // From here on, an interruption must clean up after itself.
            $this->creationStarted = true;

            $output->writeln(
                "<info>Creating Laravel 12 project: {$name}</info>"
            );

            $installer = new LaravelInstaller($runner);

            $installer->install($name, $workingDir);

            $output->writeln(
                '<info>Generating Docker configuration...</info>'
            );

            $dockerGenerator = new DockerGenerator();

            $dockerGenerator->generate($projectPath, $appPort, $dbPort);

            $output->writeln(
                '<info>Configuring environment...</info>'
            );

            $envConfigurator = new EnvConfigurator();

            $envConfigurator->configure($projectPath, $name, $appPort, $dbPort);

            $output->writeln(
                '<info>Building Docker images...</info>'
            );

            $dockerLauncher->build($projectPath);

            $output->writeln(
                '<info>Starting containers...</info>'
            );

            $dockerLauncher->up($projectPath);

            $output->writeln(
                '<info>Waiting for PostgreSQL...</info>'
            );

            $dockerLauncher->waitForDatabase($projectPath);

            $output->writeln(
                '<info>Waiting for application container...</info>'
            );

            $dockerLauncher->waitForApp($projectPath);

            $output->writeln(
                '<info>Installing Filament 4 and admin panel...</info>'
            );

            $filamentInstaller = new FilamentInstaller($dockerLauncher);

            $filamentInstaller->install($projectPath);

            $output->writeln(
                '<info>Running database migrations...</info>'
            );

            $migrationRunner = new MigrationRunner($dockerLauncher);

            $migrationRunner->migrate($projectPath);

            $output->writeln(
                '<info>Creating administrator account...</info>'
            );

            $adminUserCreator = new AdminUserCreator($dockerLauncher);

            $adminUserCreator->create(
                $projectPath,
                $adminName,
                $adminEmail,
                $adminPassword
            );

            $output->writeln('');
            $output->writeln(
                '<fg=green>✓ Project created successfully.</>'
            );
            $output->writeln('');

            $output->writeln(
                "<comment>Project:</comment> {$name}"
            );

            $output->writeln(
                '<comment>Laravel:</comment> 12'
            );

            $output->writeln(
                '<comment>PHP:</comment> 8.4'
            );

            $output->writeln(
                '<comment>Database:</comment> PostgreSQL 17'
            );

            $output->writeln(
                '<comment>Web Server:</comment> Nginx'
            );

            $output->writeln(
                '<comment>Admin Panel:</comment> Filament 4'
            );

            $output->writeln('');

            $output->writeln(
                "<info>Application URL:</info> http://localhost:{$appPort}"
            );

            $output->writeln(
                "<info>Admin Panel:</info> http://localhost:{$appPort}/admin"
            );

            $output->writeln(
                "<info>PostgreSQL:</info> localhost:{$dbPort} (database: laravel, user: laravel, password: secret)"
            );

            $output->writeln(
                "<info>Admin Name:</info> {$adminName}"
            );

            $output->writeln(
                "<info>Admin Email:</info> {$adminEmail}"
            );

            if ($adminPassword === self::DEFAULT_ADMIN_PASSWORD) {
                $output->writeln(
                    "<info>Admin Password:</info> {$adminPassword}"
                );
            } else {
                $output->writeln(
                    '<info>Admin Password:</info> (the one you entered)'
                );
            }

            $output->writeln('');

            $this->creationStarted = false;

            return Command::SUCCESS;

        } catch (Throwable $e) {

            $output->writeln('');

            $this->writeError($output,
                '<error>Project creation failed.</error>'
            );

            $output->writeln('');

            $this->writeError($output,
                '<comment>Exception:</comment> ' . get_class($e)
            );

            $this->writeError($output,
                "<error>{$e->getMessage()}</error>"
            );

            $output->writeln('');

            $this->cleanUpAfterFailure();

            return Command::FAILURE;
        }
    }

    /**
     * Print the result of the requirements check. Returns false if any
     * requirement is missing.
     */
    private function checkRequirements(OutputInterface $output): bool
    {
        $output->writeln('<info>Checking requirements (Composer, Docker, Docker Compose)...</info>');

        $problems = (new RequirementsChecker())->check();

        if ($problems === []) {
            return true;
        }

        $output->writeln('');
        $this->writeError($output, '<error>Some requirements are missing:</error>');
        $output->writeln('');

        foreach ($problems as $problem) {
            $this->writeError($output, "  <fg=red>✗</> {$problem['problem']}");
            $this->writeError($output, "    <comment>→ {$problem['hint']}</comment>");
        }

        $output->writeln('');
        $this->writeError($output, 'Nothing was created. Fix the above and run the command again.');

        return false;
    }

    /**
     * Write an error, or what the user must do about it, to stderr. Shown
     * even with --quiet ("only errors are displayed"); hidden by --silent.
     *
     * @param string|iterable<string> $message
     */
    private function writeError(?OutputInterface $output, string|iterable $message): void
    {
        if ($output === null) {
            return;
        }

        $errorOutput = $output instanceof ConsoleOutputInterface
            ? $output->getErrorOutput()
            : $output;

        $errorOutput->writeln($message, OutputInterface::VERBOSITY_QUIET);
    }

    public function getSubscribedSignals(): array
    {
        return [\SIGINT, \SIGTERM];
    }

    /**
     * Called asynchronously when the user presses Ctrl+C (SIGINT) or the
     * process receives SIGTERM. Returning an int makes Symfony exit with it.
     */
    public function handleSignal(int $signal, int|false $previousExitCode = 0): int|false
    {
        $output = $this->output;

        // Ctrl+C while the rollback triggered by an error is running: stop
        // immediately. (A second Ctrl+C during a rollback that was itself
        // started by Ctrl+C never gets here: PHP does not re-enter a signal
        // handler, so that one only kills the current child process, e.g.
        // `docker compose down`, and the rollback continues.)
        if ($this->rollingBack) {
            $output?->writeln('');
            $this->writeError($output, '<error>Rollback interrupted. Some resources may remain.</error>');
            $this->printManualCleanupHint();

            return self::EXIT_INTERRUPTED;
        }

        // Interrupted during the prompts (e.g. hidden password input):
        // nothing was created, just make sure the terminal echoes again.
        if (! $this->creationStarted) {
            $this->restoreTerminalEcho();
            $output?->writeln('');
            $output?->writeln('<comment>Aborted.</comment>');

            return self::EXIT_INTERRUPTED;
        }

        $output?->writeln('');
        $output?->writeln('');
        $this->writeError($output, '<error>Interrupted by user.</error>');
        $output?->writeln('');

        $this->cleanUpAfterFailure();

        return self::EXIT_INTERRUPTED;
    }

    /**
     * Roll back a failed or interrupted creation, unless --keep-on-failure
     * was given, in which case only print how to clean up manually.
     */
    private function cleanUpAfterFailure(): void
    {
        $this->creationStarted = false;

        if ($this->keepOnFailure) {
            $this->writeError($this->output,
                "<comment>--keep-on-failure set: leaving '{$this->projectPath}' and its containers in place.</comment>"
            );
            $this->printManualCleanupHint();

            return;
        }

        $this->rollingBack = true;

        try {
            $this->rollback($this->projectPath, $this->dockerLauncher, $this->output);
        } finally {
            $this->rollingBack = false;
        }
    }

    private function printManualCleanupHint(): void
    {
        if ($this->projectPath === null || ! is_dir($this->projectPath)) {
            return;
        }

        $this->writeError($this->output,
            "<comment>Clean up manually with:</comment> cd {$this->projectPath} && docker compose down -v --rmi local && cd .. && rm -rf {$this->projectName}"
        );
        $this->output?->writeln('');
    }

    private function restoreTerminalEcho(): void
    {
        if (\DIRECTORY_SEPARATOR !== '\\' && Terminal::hasSttyAvailable()) {
            @shell_exec('stty echo 2>/dev/null');
        }
    }

    /**
     * Undo a failed project creation: tear down any Docker resources the
     * project started and delete the project directory.
     *
     * Only called after the "directory already exists" guard passed, so
     * anything at $projectPath was created by this run.
     */
    private function rollback(
        string $projectPath,
        DockerLauncher $dockerLauncher,
        OutputInterface $output
    ): void {

        if (! is_dir($projectPath)) {
            return;
        }

        $output->writeln('<info>Rolling back: removing created resources...</info>');

        if (file_exists($projectPath . '/docker-compose.yml')) {

            $output->writeln('<info>  Stopping containers and removing volumes...</info>');

            if (! $dockerLauncher->down($projectPath)) {
                $this->writeError($output,
                    '<comment>  Could not run "docker compose down". Some containers, volumes or images may remain.</comment>'
                );
            }
        }

        $output->writeln("<info>  Deleting {$projectPath}...</info>");

        try {
            $this->removeDirectory($projectPath);
        } catch (Throwable $e) {
            $this->writeError($output,
                "<comment>  Could not delete '{$projectPath}': {$e->getMessage()}</comment>"
            );
            $this->writeError($output,
                "<comment>  Remove it manually (it may need sudo if files are owned by root).</comment>"
            );
            $output->writeln('');

            return;
        }

        $output->writeln('<info>Rollback complete.</info>');
        $output->writeln('');
    }

    /**
     * Resolve project configuration values.
     *
     * Returns null on invalid input (an error has already been printed).
     *
     * @return array{appPort:int,dbPort:int,adminName:string,adminEmail:string,adminPassword:string}|null
     */
    private function resolveConfiguration(
        InputInterface $input,
        OutputInterface $output
    ): ?array {

        $interactive = (bool) $input->getOption('interactive');

        $helper = $this->getHelper('question');

        $portChecker = new PortChecker();

        if ($interactive) {
            $output->writeln('<info>Project configuration</info>');
            $output->writeln('<comment>Press Enter to accept the default value shown in brackets.</comment>');
            $output->writeln('');
        }

        $appPort = $this->resolvePort(
            $input, $output, $helper, $portChecker,
            'port', 'Application port', self::DEFAULT_APP_PORT, [], $interactive
        );

        if ($appPort === null) {
            return null;
        }

        $dbPort = $this->resolvePort(
            $input, $output, $helper, $portChecker,
            'db-port', 'PostgreSQL port', self::DEFAULT_DB_PORT, [$appPort], $interactive
        );

        if ($dbPort === null) {
            return null;
        }

        if (! $interactive) {
            return [
                'appPort'       => $appPort,
                'dbPort'        => $dbPort,
                'adminName'     => self::DEFAULT_ADMIN_NAME,
                'adminEmail'    => self::DEFAULT_ADMIN_EMAIL,
                'adminPassword' => self::DEFAULT_ADMIN_PASSWORD,
            ];
        }

        // Admin name
        $nameQuestion = new Question(
            sprintf(
                'Administrator name [%s]: ',
                self::DEFAULT_ADMIN_NAME
            ),
            self::DEFAULT_ADMIN_NAME
        );

        $nameQuestion->setValidator(function ($answer) {

            $answer = trim((string) $answer);

            return $answer === '' ? self::DEFAULT_ADMIN_NAME : $answer;
        });

        $adminName = $helper->ask($input, $output, $nameQuestion);

        // Admin email
        $emailQuestion = new Question(
            sprintf(
                'Administrator email [%s]: ',
                self::DEFAULT_ADMIN_EMAIL
            ),
            self::DEFAULT_ADMIN_EMAIL
        );

        $emailQuestion->setValidator(function ($answer) {

            $answer = trim((string) $answer);

            if ($answer === '') {
                return self::DEFAULT_ADMIN_EMAIL;
            }

            if (! filter_var($answer, FILTER_VALIDATE_EMAIL)) {
                throw new \RuntimeException(
                    'Please enter a valid email address.'
                );
            }

            return $answer;
        });

        $adminEmail = $helper->ask($input, $output, $emailQuestion);

        // Admin password (hidden input, with confirmation)
        $adminPassword = $this->askForPassword($input, $output, $helper);

        if ($adminPassword === null) {
            return null;
        }

        $output->writeln('');

        return [
            'appPort'       => $appPort,
            'dbPort'        => $dbPort,
            'adminName'     => $adminName,
            'adminEmail'    => $adminEmail,
            'adminPassword' => $adminPassword,
        ];
    }

    /**
     * Decide which host port to use for one service.
     *
     * - Given with --port / --db-port: must be valid and free, else error.
     * - Interactive: asks, proposing the first free port from the default;
     *   a busy port is rejected and asked again.
     * - Otherwise: the default, or the next free port if it is taken.
     *
     * @param int[] $exclude Ports already assigned to other services.
     */
    private function resolvePort(
        InputInterface $input,
        OutputInterface $output,
        $helper,
        PortChecker $portChecker,
        string $option,
        string $label,
        int $default,
        array $exclude,
        bool $interactive
    ): ?int {

        $given = $input->getOption($option);

        if ($given !== null) {

            try {
                $port = PortChecker::parse((string) $given);
                $portChecker->assertUsable($port, $exclude);
            } catch (\RuntimeException $e) {
                $this->writeError($output, "<error>--{$option}: {$e->getMessage()}</error>");

                return null;
            }

            return $port;
        }

        $proposed = $portChecker->findFreePort($default, $exclude);

        if ($proposed === null) {
            $this->writeError($output,
                "<error>No free port found near {$default} for {$label}. Choose one with --{$option}.</error>"
            );

            return null;
        }

        if (! $interactive) {

            if ($proposed !== $default) {
                $output->writeln(
                    "<comment>{$label} {$default} is already in use; using {$proposed} instead.</comment>"
                );
            }

            return $proposed;
        }

        $question = new Question(
            sprintf('%s [%d]: ', $label, $proposed),
            (string) $proposed
        );

        $question->setValidator(function ($answer) use ($proposed, $exclude, $portChecker) {

            $answer = trim((string) $answer);

            if ($answer === '') {
                return $proposed;
            }

            $port = PortChecker::parse($answer);

            $portChecker->assertUsable($port, $exclude);

            return $port;
        });

        return $helper->ask($input, $output, $question);
    }

    private function askForPassword(
        InputInterface $input,
        OutputInterface $output,
        $helper
    ): ?string {

        $maxAttempts = 3;

        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {

            $passwordQuestion = new Question(
                sprintf(
                    'Administrator password (leave empty for default "%s"): ',
                    self::DEFAULT_ADMIN_PASSWORD
                )
            );

            $passwordQuestion->setHidden(true);
            $passwordQuestion->setHiddenFallback(false);

            $password = $helper->ask($input, $output, $passwordQuestion);

            $password = (string) $password;

            if ($password === '') {
                return self::DEFAULT_ADMIN_PASSWORD;
            }

            $confirmQuestion = new Question(
                'Confirm administrator password: '
            );

            $confirmQuestion->setHidden(true);
            $confirmQuestion->setHiddenFallback(false);

            $confirmation = (string) $helper->ask($input, $output, $confirmQuestion);

            if ($password === $confirmation) {
                return $password;
            }

            $output->writeln(
                '<error>Passwords do not match. Please try again.</error>'
            );
        }

        $output->writeln(
            '<error>Too many failed attempts. Aborting.</error>'
        );

        return null;
    }

    /**
     * Delete the project directory. After Ctrl+C, the interrupted child
     * process (composer, docker build...) may still be finishing and
     * writing files, so retry a couple of times before giving up.
     */
    private function removeDirectory(string $path): void
    {
        $filesystem = new Filesystem();

        $attempts = 3;

        for ($i = 1; ; $i++) {
            try {
                $filesystem->remove($path);

                return;
            } catch (Throwable $e) {
                if ($i >= $attempts) {
                    throw $e;
                }

                sleep(1);
            }
        }
    }
}
