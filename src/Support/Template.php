<?php

declare(strict_types=1);

namespace OpenHosting\Support;

use RuntimeException;

/**
 * Minimal {{placeholder}} engine shared by the nginx vhost templates and the
 * PHP-FPM pool templates.
 *
 * Templates are plain files with the CloudPanel placeholder contract. Rendering
 * fails loudly when a placeholder has no value and when the result still
 * contains one, so a half-rendered configuration can never reach nginx or
 * PHP-FPM.
 */
final class Template
{
    /**
     * @param array<string, string|int|bool> $variables
     */
    public static function render(string $contents, array $variables, string $source = 'template'): string
    {
        $rendered = preg_replace_callback(
            '/\{\{\s*([a-zA-Z0-9_]+)\s*\}\}/',
            static function (array $match) use ($variables, $source): string {
                $key = $match[1];

                if (!array_key_exists($key, $variables)) {
                    throw new RuntimeException(sprintf('Missing template variable "%s" in "%s".', $key, $source));
                }

                $value = $variables[$key];

                return match (true) {
                    is_bool($value) => $value ? 'true' : 'false',
                    default => (string) $value,
                };
            },
            $contents,
        );

        if ($rendered === null) {
            throw new RuntimeException(sprintf('Unable to render template "%s".', $source));
        }

        if (preg_match('/\{\{\s*[a-zA-Z0-9_]+\s*\}\}/', $rendered) === 1) {
            throw new RuntimeException(sprintf('Template "%s" still contains unresolved placeholders.', $source));
        }

        return $rendered;
    }

    public static function load(string $path): string
    {
        if (!is_file($path)) {
            throw new RuntimeException(sprintf('Template "%s" was not found.', $path));
        }

        $contents = file_get_contents($path);

        if ($contents === false) {
            throw new RuntimeException(sprintf('Unable to read template "%s".', $path));
        }

        return $contents;
    }
}
