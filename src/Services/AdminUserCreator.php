<?php

namespace KodaInit\Services;

use Symfony\Component\Process\Process;

class AdminUserCreator
{
    /**
     * PHP run inside the container by `artisan tinker`. It is a constant:
     * the admin's name, email and password never become part of the code
     * or of the command line. They travel as environment variables, which
     * other users cannot see in `ps` and need no escaping.
     *
     * Hash::make() is kept even though Laravel 12's User model hashes the
     * password through its "hashed" cast: the cast leaves an already hashed
     * value untouched, and the password stays hashed if a project removes
     * the cast.
     */
    private const TINKER_CODE = <<<'PHP'
        App\Models\User::updateOrCreate(
            ['email' => getenv('KODA_ADMIN_EMAIL')],
            [
                'name' => getenv('KODA_ADMIN_NAME'),
                'password' => Illuminate\Support\Facades\Hash::make(getenv('KODA_ADMIN_PASSWORD')),
                'email_verified_at' => now(),
            ]
        );
        PHP;

    public function create(
        string $projectPath,
        string $name = 'Administrator',
        string $email = 'admin@koda.local',
        string $password = 'password'
    ): void {

        $process = new Process(
            [
                'docker',
                'compose',
                'exec',
                '-T',
                '--user',
                'www-data',
                // "-e NAME" without "=value": Compose takes the value from
                // its own environment (set below), so it is not in argv.
                '-e', 'KODA_ADMIN_NAME',
                '-e', 'KODA_ADMIN_EMAIL',
                '-e', 'KODA_ADMIN_PASSWORD',
                'app',
                'php',
                'artisan',
                'tinker',
                '--execute=' . self::TINKER_CODE,
            ],
            $projectPath,
            [
                'KODA_ADMIN_NAME'     => $name,
                'KODA_ADMIN_EMAIL'    => $email,
                'KODA_ADMIN_PASSWORD' => $password,
            ]
        );

        $process->mustRun();
    }
}
