<?php

namespace KodaInit\Services;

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
