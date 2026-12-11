# Koda Init

Koda Init is an open-source CLI tool that bootstraps a complete Laravel development environment in a single command.

The goal is to eliminate repetitive project setup and provide a ready-to-develop stack including:

- Laravel 12
- PHP 8.4
- PostgreSQL 17
- Docker
- Nginx
- Filament 4

---

## Features

- Create a fresh Laravel 12 project
- Generate Docker infrastructure automatically
- Configure PostgreSQL 17
- Build and start containers
- Run database migrations
- Install Filament 4
- Create an administrator account automatically
- Interactive configuration wizard (custom ports and admin credentials)
- Automatic free-port detection, so several projects can run side by side
- Automatic rollback on failure or Ctrl+C
- Host-aligned file permissions (no `sudo` needed to delete generated projects on Linux/WSL2)
- Projects are always created in the directory where you run the command, not inside `koda-init/`
- Ready-to-use development environment
- Run it with one command, without installing anything (single-file PHAR)

---

## Stack

| Component  | Version | Docker image          |
| ---------- | ------- | --------------------- |
| PHP        | 8.4     | `php:8.4-fpm-trixie`  |
| Laravel    | 12      |                       |
| PostgreSQL | 17      | `postgres:17-trixie`  |
| Nginx      | 1.30    | `nginx:1.30-alpine`   |
| Composer   | 2.11    | `composer:2.11`       |
| Filament   | 4       |                       |

Images are pinned to a release line: they still receive patch updates,
but a new major version or Debian release never changes a generated
project by surprise.

---

## Requirements

Before using Koda Init, ensure the following tools are installed:

- PHP 8.4+ (with the `zlib` extension, enabled by default in most builds)
- Composer (Koda Init uses it to create the Laravel project)
- Docker
- Docker Compose
- `curl` or `wget` (only to run Koda Init without installing it)

Verify your installation:

```bash
php -v
composer --version
docker --version
docker compose version
```

Koda Init checks these automatically before creating anything (and
before asking any question in interactive mode). If something is
missing, it says what and how to fix it, for example:

```text
Some requirements are missing:

  ✗ The Docker daemon is not running.
    → Start Docker Desktop on Windows and check that WSL integration is enabled for this distro.

Nothing was created. Fix the above and run the command again.
```

> Optional PHP extensions, usually present on Linux, macOS and WSL2:
> `pcntl` for the automatic rollback on Ctrl+C, and `posix` so files
> created inside the containers belong to your user. Koda Init works
> without them: Ctrl+C then just stops the process, and the container
> user gets UID/GID 1000.

---

## Installation

There are three ways to use Koda Init. Pick one.

### Option 1: Run without installing (recommended)

Like `npx`, this downloads the latest release to a temporary folder, runs
it, and deletes it when done. Nothing is installed or left behind.

Run it **from the folder where you want the project to be created**:

```bash
curl -fsSL https://raw.githubusercontent.com/SoltDown99/kodainit/master/koda.sh | bash -s -- init crm
```

Everything after `--` is passed to Koda Init, so all options work:

```bash
curl -fsSL https://raw.githubusercontent.com/SoltDown99/kodainit/master/koda.sh | bash -s -- init crm --interactive
```

Equivalent form, without the pipe:

```bash
bash <(curl -fsSL https://raw.githubusercontent.com/SoltDown99/kodainit/master/koda.sh) init crm -i
```

To use a specific version instead of the latest:

```bash
curl -fsSL https://raw.githubusercontent.com/SoltDown99/kodainit/master/koda.sh | KODA_VERSION=v0.2.0 bash -s -- init crm
```

> Running a script piped from the internet executes code on your machine.
> You can read [`koda.sh`](koda.sh) first; it only downloads `koda.phar`
> from this repository's releases and runs it with PHP.

### Option 2: Download the PHAR

`koda.phar` is a single self-contained file published on every
[release](https://github.com/SoltDown99/kodainit/releases). Download it
once and reuse it:

```bash
curl -fsSL -o koda.phar https://github.com/SoltDown99/kodainit/releases/latest/download/koda.phar
php koda.phar init crm
```

To call it as `koda` from anywhere, move it to a folder in your `PATH`:

```bash
chmod +x koda.phar
mv koda.phar ~/.local/bin/koda
koda init crm
```

To update, download it again.

### Option 3: From source

For development or contributing:

```bash
git clone https://github.com/SoltDown99/kodainit.git koda-init
cd koda-init
composer install
chmod +x bin/koda
```

Then run `./bin/koda init crm` (or `path/to/koda-init/bin/koda init crm`
from another folder).

---

## Usage

The examples below use `./bin/koda` (Option 3). With the other options,
replace it with `php koda.phar`, `koda`, or the `curl ... | bash -s --`
one-liner; the arguments are the same.

### Project location

Koda Init always creates the project in **the directory where you run the command**, regardless of where `koda-init` is cloned. For example, if your workspace is `~/proyectos/` and `koda-init` is cloned inside it:

```text
~/proyectos/
├── koda-init/     ← cloned repo
└── crm/           ← project gets created here ✓
```

```bash
# Standing in ~/proyectos/
~/proyectos$ ./koda-init/bin/koda init crm
```

The project will be created at `~/proyectos/crm`, not inside `~/proyectos/koda-init/crm`.

### Project name rules

The project name is used as the directory name and as the Docker Compose
project name, so it must:

- contain only lowercase letters, digits, `-` and `_`
- start with a letter or a digit
- be at most 64 characters long
- be a plain name, not a path (`../crm` or `apps/crm` are rejected)

If the name is invalid, Koda Init suggests a valid one:

```text
$ ./bin/koda init "Mi Proyecto"
Invalid project name 'Mi Proyecto': use only lowercase letters, digits, "-" and "_", starting with a letter or digit.
Did you mean: mi-proyecto
```

---

### Quick start (default configuration)

Create a new project with the default settings:

```bash
./bin/koda init crm
```

This uses the default ports (`8888` for the app, `54320` for PostgreSQL)
and the default administrator account (`admin@koda.local` / `password`),
without asking any questions.

---

### Ports

Each generated project publishes two ports on your machine:

| Service    | Default | Option      | `.env` variable   |
| ---------- | ------- | ----------- | ----------------- |
| App (Nginx)| `8888`  | `--port`, `-p` | `APP_PORT`   |
| PostgreSQL | `54320` | `--db-port` | `FORWARD_DB_PORT` |

The defaults are deliberately uncommon (not `80`, `8080`, `8000` or
`5432`) to avoid clashing with other local services.

Before creating anything, Koda Init checks that the ports are free:

- **Default ports:** if a default port is taken (for example by another
  project generated with Koda Init), the next free one is used and you are
  told so: `Application port 8888 is already in use; using 8889 instead.`
- **Ports you choose:** if the port is taken, the command stops and
  suggests a free one.

```bash
./bin/koda init crm --port=9000 --db-port=54400
```

The ports are stored in the project's `.env` (`APP_PORT`,
`FORWARD_DB_PORT`, and `APP_URL`). To move an existing project to other
ports, edit them there and run `docker compose up -d`.

---

### Interactive mode

Use the `--interactive` (or `-i`) flag to customize the project during creation:

```bash
./bin/koda init crm --interactive
```

```bash
./bin/koda init crm -i
```

In interactive mode, Koda Init will ask for:

- **Application port** — the host port used to access the app via Nginx
  (default: `8888`, or the next free one).
- **PostgreSQL port** — the host port to connect to the database from your
  machine (default: `54320`, or the next free one).

  Ports must be numbers between `1` and `65535`; a port already in use is
  rejected and asked again.
- **Administrator name** (default: `Administrator`)
- **Administrator email** (default: `admin@koda.local`), validated as a
  proper email address.
- **Administrator password** — entered with hidden input and confirmed by
  typing it twice. Leave empty to keep the default password (`password`).

Pressing **Enter** on any prompt accepts the default value shown in brackets.

---

### What Koda Init does

Regardless of the mode used, Koda Init will automatically:

1. Create a new Laravel project in your current directory
2. Generate Docker configuration (using the configured ports)
3. Configure the environment in both `.env` and `.env.example`: project
   name (`APP_NAME`), `APP_URL` with the app port, the PostgreSQL
   connection, and the host ports. The unused SQLite database
   (`database/database.sqlite`) that Laravel creates by default is removed.
4. Build Docker images
5. Start containers
6. Install Filament
7. Run migrations
8. Create an administrator account (using the configured credentials)

### Failure handling

If any step fails, Koda Init rolls back automatically: it runs
`docker compose down --volumes --remove-orphans --rmi local` (when the
Docker files were already generated) and deletes the project directory,
so you can simply run the command again.

The same rollback runs if you interrupt the process with **Ctrl+C**
(or it receives `SIGTERM`); the command then exits with code `130`.
Interrupting during the interactive questions just aborts, since nothing
has been created yet. Signal handling requires the PHP `pcntl` extension
(available on Linux, macOS and WSL2; not on native Windows). Without it,
Ctrl+C stops the process without rolling back: clean up with
`docker compose down -v --rmi local` in the project folder and delete it.

To keep everything in place for debugging, pass `--keep-on-failure`:

```bash
./bin/koda init crm --keep-on-failure
```

---

## Generated Project Structure

```text
crm/
├── app/
├── bootstrap/
├── config/
├── database/
├── docker/
│   ├── nginx/
│   └── php/
├── public/
├── resources/
├── routes/
├── storage/
├── docker-compose.yml
└── artisan
```

---

## File Permissions

When containers write to bind-mounted directories (e.g. `storage`,
`bootstrap/cache`, `vendor`), files can end up owned by `root` or by a
UID that doesn't match your host user — making the generated project
hard or impossible to delete without `sudo`.

Koda Init avoids this in two complementary ways:

1. **UID/GID alignment** — detects your host user's UID and GID (via
   `posix_getuid()` / `posix_getgid()`) when generating the project, and
   passes them as build arguments to the PHP container. The container's
   `www-data` user is aligned to match your host user.

2. **Running as `www-data`** — every command executed inside the container
   during setup (`composer require`, `php artisan migrate`,
   `php artisan filament:install`, `php artisan tinker`) runs as
   `www-data` via `docker compose exec --user www-data`. Since `www-data`
   shares your host UID/GID, every file created — including `vendor/`,
   `storage/`, and `bootstrap/cache/` — is owned by you on the host.

| Platform       | Behavior                                                                   |
| -------------- | -------------------------------------------------------------------------- |
| Linux          | UID/GID detected automatically. `rm -rf myproject` works without `sudo`.   |
| macOS          | UID/GID detected automatically. Docker Desktop handles ownership natively. |
| Windows (WSL2) | UID/GID detected from the WSL2 user. Docker Desktop handles the bridge.    |

### Fixing a project created before this change

If a project was generated by an older version of Koda Init, some files
(typically inside `vendor/`) may be owned by `root` and can't be deleted
with `rm -rf`. Fix it in two steps:

1. Reclaim ownership (run from the project root):

   ```bash
   docker compose exec --user root app chown -R www-data:www-data /var/www/html
   ```

2. Rebuild the image so future commands run as the correctly-aligned user:

   ```bash
   docker compose build --no-cache
   docker compose up -d
   ```

After this, the project can be deleted normally without `sudo`.

---

## Accessing the Application

Application:

```text
http://localhost:8888
```

> If you used `--interactive` and chose a different port, replace `8888`
> with the port you configured.

Filament Admin Panel:

```text
http://localhost:8888/admin
```

Default Administrator:

```text
Email:    admin@koda.local
Password: password
```

> If you used `--interactive`, the admin panel uses the credentials
> you provided during setup instead of the defaults above.

> Change the administrator credentials immediately after the first login.

Uploads up to **100 MB** are accepted (nginx `client_max_body_size` and
PHP `upload_max_filesize` / `post_max_size`). To change the limit, edit
`docker/nginx/default.conf` and the `uploads.ini` line in
`docker/php/Dockerfile`, then run `docker compose up -d --build`.

Database (from your machine, e.g. TablePlus or DBeaver):

```text
Host:     localhost
Port:     54320   (or the one you configured)
Database: laravel
User:     laravel
Password: secret
```

---

## Koda Init Project Structure

```text
koda-init/
├── .github/workflows/
│   ├── tests.yml      ← runs the test suite on every push and pull request
│   └── release.yml    ← builds koda.phar on every version tag
├── bin/
│   └── koda           ← CLI entrypoint
├── src/
│   ├── Commands/
│   ├── Services/
│   └── Support/
├── templates/         ← Docker / Nginx stubs copied into new projects
├── tests/             ← PHPUnit tests (no Docker needed)
├── box.json           ← PHAR build configuration (Box)
├── koda.sh            ← run-without-installing launcher
├── composer.json
├── phpunit.xml.dist
└── README.md
```

---

## Running the tests

```bash
composer install
composer test        # or: vendor/bin/phpunit
```

`composer.lock` is committed, so tests, CI and the released PHAR all use
the same dependency versions. After changing `composer.json`, run
`composer update` and commit the updated lock file.

The tests do not need Docker, network access, or free
ports 8888/54320. External tools are replaced by small fake `docker` and
`composer` scripts placed first in `PATH`, which record the commands they
receive. This covers the whole `koda init` flow, including the rollback,
without creating real containers. The only test that uses the real Docker
CLI (`docker compose config`, to validate the generated
`docker-compose.yml`) is skipped when Docker is not installed.

GitHub Actions runs the suite on every push and pull request, and again
before building a release.

---

## Releasing (maintainers)

Releases are automated. Push a version tag and GitHub Actions runs the
tests, builds `koda.phar`, checks it, and attaches it to a new GitHub release:

```bash
git tag v0.2.0
git push origin v0.2.0
```

From then on, `koda.sh` and the "latest" download link serve that version.

To build the PHAR locally, install [Box](https://github.com/box-project/box)
and run:

```bash
composer install --no-dev
php -d phar.readonly=0 box.phar compile    # output: build/koda.phar
```

---

## Roadmap

### v0.2.0

- [x] Custom admin credentials
- [x] Custom ports (`--port`, `--db-port`)
- [x] Port availability check (detect ports already in use on the host)
- [x] Project configuration wizard (`--interactive` flag)
- [x] Host-aligned file permissions (no `sudo` on delete)
- [x] Projects created in the caller's working directory
- [x] Run without installing (`koda.sh` + PHAR on GitHub releases)
- [x] Automated tests (PHPUnit) on every push
- [ ] Global Composer installation (`composer global require`): the entrypoint already supports it; it needs the package to be published on Packagist

### v0.3.0

- Optional Redis container
- Optional Queue worker
- Mailpit support
- HTTPS local development

### v1.0.0

- Production-ready scaffolding
- Multiple stack presets
- Package ecosystem
- Plugin architecture

---

## Contributing

Contributions, suggestions, and bug reports are welcome.

Please open an issue or submit a pull request.

---

## License

This project is open-sourced software licensed under the [MIT license](LICENSE).

---

## Author

Hector Daniel M.

GitHub: https://github.com/SoltDown99
