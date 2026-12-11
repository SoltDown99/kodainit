<?php

namespace KodaInit\Support;

use Symfony\Component\String\UnicodeString;

/**
 * Rules for the project name.
 *
 * The name becomes the directory name and, through it, the Docker Compose
 * project name (used for container, network, volume and image names).
 * Compose only accepts lowercase letters, digits, "-" and "_", starting
 * with a letter or digit.
 */
final class ProjectName
{
    public const PATTERN = '/^[a-z0-9][a-z0-9_-]*$/';

    public const MAX_LENGTH = 64;

    /**
     * Returns a human-readable reason why $name is not a valid project
     * name, or null if it is valid.
     */
    public static function validate(string $name): ?string
    {
        if ($name === '') {
            return 'the name cannot be empty.';
        }

        if (strlen($name) > self::MAX_LENGTH) {
            return sprintf(
                'the name cannot be longer than %d characters.',
                self::MAX_LENGTH
            );
        }

        if (str_contains($name, '/') || str_contains($name, '\\')) {
            return 'it must be a directory name, not a path. Run the command from the folder where the project should be created.';
        }

        if (! preg_match(self::PATTERN, $name)) {
            return 'use only lowercase letters, digits, "-" and "_", starting with a letter or digit.';
        }

        return null;
    }

    /**
     * Build a valid project name from an invalid one ("My App" -> "my-app"),
     * or null if nothing usable remains (or it is still invalid).
     */
    public static function suggest(string $name): ?string
    {
        // For paths, suggest only the last segment.
        $base = basename(str_replace('\\', '/', $name));

        // Transliterate first so "ñandú" becomes "nandu" instead of losing letters.
        $slug = strtolower((new UnicodeString($base))->ascii()->toString());
        $slug = preg_replace('/[^a-z0-9_-]+/', '-', $slug);
        $slug = preg_replace('/-{2,}/', '-', $slug);
        $slug = trim($slug, '-_');
        $slug = substr($slug, 0, self::MAX_LENGTH);
        $slug = rtrim($slug, '-_');

        if ($slug === '' || $slug === $name || self::validate($slug) !== null) {
            return null;
        }

        return $slug;
    }
}
