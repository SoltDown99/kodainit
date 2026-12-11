<?php

namespace KodaInit\Services;

use RuntimeException;

/**
 * Detects whether a TCP port on the host is already taken (by a local
 * service or by another Docker container publishing it), so the generated
 * project does not fail later on `docker compose up`.
 */
class PortChecker
{
    /** How many ports above the preferred one to try when looking for a free one. */
    private const SEARCH_RANGE = 100;

    /**
     * Parse a port number typed by the user (option value or answer).
     *
     * @throws RuntimeException if the value is not a valid port number.
     */
    public static function parse(string $value): int
    {
        $value = trim($value);

        if (! ctype_digit($value)) {
            throw new RuntimeException('Port must be a number.');
        }

        $port = (int) $value;

        if ($port < 1 || $port > 65535) {
            throw new RuntimeException('Port must be between 1 and 65535.');
        }

        return $port;
    }

    /**
     * @param int[] $exclude Ports already assigned to other services of the project.
     *
     * @throws RuntimeException if the port is taken or already assigned.
     */
    public function assertUsable(int $port, array $exclude = []): void
    {
        if (in_array($port, $exclude, true)) {
            throw new RuntimeException(
                "Port {$port} is already used by another service of this project."
            );
        }

        if ($this->isInUse($port)) {

            $free = $this->findFreePort($port + 1, $exclude);

            throw new RuntimeException(
                "Port {$port} is already in use on this machine."
                . ($free !== null ? " Try {$free}." : '')
            );
        }
    }

    /**
     * Returns true when the port is known to be in use.
     *
     * The check tries to bind the port on all interfaces. Ports below 1024
     * need root to bind, so a "permission denied" result means "unknown",
     * not "busy": in that case the port is assumed to be free.
     */
    public function isInUse(int $port): bool
    {
        $server = @stream_socket_server(
            "tcp://0.0.0.0:{$port}",
            $errorCode,
            $errorMessage
        );

        if ($server !== false) {
            fclose($server);

            return false;
        }

        if (stripos((string) $errorMessage, 'permission denied') !== false) {
            return false;
        }

        return true;
    }

    /**
     * Returns the first free port starting at $preferred, skipping the
     * ports in $exclude, or null if none is free in the search range.
     *
     * @param int[] $exclude
     */
    public function findFreePort(int $preferred, array $exclude = []): ?int
    {
        $last = min(65535, $preferred + self::SEARCH_RANGE);

        for ($port = $preferred; $port <= $last; $port++) {

            if (in_array($port, $exclude, true)) {
                continue;
            }

            if (! $this->isInUse($port)) {
                return $port;
            }
        }

        return null;
    }
}
