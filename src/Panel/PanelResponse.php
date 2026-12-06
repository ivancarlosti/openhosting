<?php

declare(strict_types=1);

namespace OpenHosting\Panel;

/**
 * One HTTP answer, built by `FrontController` and sent by `public/index.php`.
 *
 * Keeping the response a plain value object is what lets the routing,
 * redirects and status codes be unit tested without a web server.
 */
final class PanelResponse
{
    /**
     * @param array<string, string> $headers
     */
    public function __construct(
        public readonly int $status,
        public readonly string $body = '',
        public readonly array $headers = [],
    ) {
    }

    public static function html(string $body, int $status = 200): self
    {
        return new self($status, $body, [
            'Content-Type' => 'text/html; charset=utf-8',
            // Nothing on the panel page is meant to be cached: a signed-out
            // browser must not get the dashboard back from the disk cache.
            'Cache-Control' => 'no-store, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'same-origin',
            'X-Frame-Options' => 'DENY',
        ]);
    }

    /**
     * @param array<string, string|int|bool|null> $payload
     */
    public static function json(array $payload, int $status = 200): self
    {
        return new self(
            $status,
            json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            ['Content-Type' => 'application/json; charset=utf-8', 'Cache-Control' => 'no-store, max-age=0'],
        );
    }

    public static function redirect(string $location, int $status = 302): self
    {
        return new self($status, '', [
            'Location' => $location,
            'Cache-Control' => 'no-store, max-age=0',
        ]);
    }

    public function send(): void
    {
        http_response_code($this->status);

        foreach ($this->headers as $name => $value) {
            header($name . ': ' . $value);
        }

        if ($this->body !== '') {
            echo $this->body;
        }
    }
}
