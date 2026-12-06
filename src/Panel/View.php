<?php

declare(strict_types=1);

namespace OpenHosting\Panel;

use OpenHosting\Auth\Csrf;
use OpenHosting\Auth\Session;
use Twig\Environment;

/**
 * Renders a panel page with the context every layout needs.
 *
 * `FrontController` and `SiteController` both answer HTTP and both need the same
 * three things on every page: the status block, the CSRF token and the flash
 * message. Keeping that in one place is what lets the two controllers stay
 * small, and it is also why an error page looks the same no matter which
 * controller produced it.
 *
 * The instance is stateless, but it does read the session: `render()` consumes
 * the flash message, so exactly one render per request is correct.
 */
final class View
{
    public function __construct(
        private readonly Environment $twig,
        private readonly PanelStatus $status,
        private readonly Session $session,
    ) {
    }

    /**
     * @param array<string, mixed>  $context
     * @param array<string, string> $headers
     */
    public function render(string $template, array $context, int $status = 200, array $headers = []): PanelResponse
    {
        $response = PanelResponse::html($this->twig->render($template, $this->context($context)), $status);

        return $headers === []
            ? $response
            : new PanelResponse($response->status, $response->body, $response->headers + $headers);
    }

    /**
     * Everything a view may reference. `strict_variables` is on, so an
     * incomplete context is a loud failure instead of a blank card.
     *
     * @param array<string, mixed> $context
     *
     * @return array<string, mixed>
     */
    public function context(array $context): array
    {
        return $context + [
            'status' => $this->status->toContext(),
            'user' => null,
            'csrf' => $this->session->csrfToken(),
            'flash' => $this->session->consumeFlash(),
        ];
    }

    /**
     * @param array<string, string> $headers
     */
    public function error(string $title, string $message, int $status = 400, array $headers = []): PanelResponse
    {
        return $this->render('error.html.twig', ['title' => $title, 'message' => $message], $status, $headers);
    }

    public function csrfRejected(int $status = 400): PanelResponse
    {
        return $this->error('The form expired', Csrf::failureMessage(), $status);
    }

    public function notFound(string $path): PanelResponse
    {
        return $this->error('Not found', sprintf('No panel page is registered at "%s".', $path), 404);
    }

    public function databaseUnavailable(): PanelResponse
    {
        return $this->error(
            'Panel database unavailable',
            'The panel cannot reach its MariaDB database, so sign-in and site management are disabled. '
            . 'Check /opt/openhosting/shared/.env and run "sudo ohctl db:check".',
            503,
        );
    }

    public function forbidden(string $message): PanelResponse
    {
        return $this->error('Not allowed', $message, 403);
    }

    /**
     * @param list<string> $allowed
     */
    public function methodNotAllowed(array $allowed): PanelResponse
    {
        return $this->error(
            'Method not allowed',
            sprintf('This page only answers: %s.', implode(', ', $allowed)),
            405,
            ['Allow' => implode(', ', $allowed)],
        );
    }
}
