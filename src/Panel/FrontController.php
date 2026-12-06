<?php

declare(strict_types=1);

namespace OpenHosting\Panel;

use InvalidArgumentException;
use OpenHosting\Auth\AccountValidator;
use OpenHosting\Auth\AuthService;
use OpenHosting\Auth\Csrf;
use OpenHosting\Auth\EventLog;
use OpenHosting\Auth\PasswordPolicy;
use OpenHosting\Auth\Session;
use PDOException;
use Twig\Environment;

/**
 * The panel router.
 *
 * A deliberately small surface - five routes - because the panel this release
 * ships is the sign-in shell: the installer can verify it, the operator can
 * create the first administrator, and site management stays in `ohctl` until
 * the site wizard lands.
 *
 * Rules that matter:
 *  * `/setup` exists only while the `users` table is empty (404 afterwards),
 *  * every mutation requires the CSRF token from the current session,
 *  * a sign-in failure says the same thing for "no such user" and "wrong
 *    password", and says nothing about a disabled account,
 *  * an unsupported method gets 405 + `Allow`, not a 404.
 */
final class FrontController
{
    public const ROUTES = ['/', '/health', '/login', '/logout', '/setup'];

    private const READ_METHODS = ['GET', 'HEAD'];

    public function __construct(
        private readonly Environment $twig,
        private readonly PanelStatus $status,
        private readonly ?AuthService $auth,
        private readonly Session $session,
        private readonly ?EventLog $events = null,
    ) {
    }

    /**
     * @param array<string, mixed> $post
     */
    public function handle(string $method, string $uri, array $post = [], ?string $ipAddress = null): PanelResponse
    {
        $path = self::path($uri);
        $method = strtoupper($method);

        if (!in_array($method, [...self::READ_METHODS, 'POST'], true)) {
            return $this->methodNotAllowed([...self::READ_METHODS, 'POST']);
        }

        $isPost = $method === 'POST';

        if ($path === '/health') {
            return $isPost ? $this->methodNotAllowed(self::READ_METHODS) : $this->health();
        }

        if ($path === '/logout') {
            return $isPost ? $this->logout($post) : $this->methodNotAllowed(['POST']);
        }

        if ($path === '/login') {
            return $isPost ? $this->login($post, $ipAddress) : $this->loginForm();
        }

        if ($path === '/setup') {
            return $isPost ? $this->setup($post, $ipAddress) : $this->setupForm();
        }

        if ($path === '/' || $path === '/index.php') {
            return $this->dashboard();
        }

        return $this->notFound($path);
    }

    private function dashboard(): PanelResponse
    {
        if ($this->auth === null) {
            return $this->databaseUnavailable();
        }

        $userId = $this->session->userId();

        if ($userId === null) {
            return PanelResponse::redirect($this->auth->hasAccounts() ? '/login' : '/setup');
        }

        $user = $this->auth->user($userId);

        if ($user === null) {
            // The account was deleted while the session was still alive: end the
            // session instead of rendering half a page.
            $this->session->logout();

            return PanelResponse::redirect('/login');
        }

        return $this->render('dashboard.html.twig', [
            'title' => 'Dashboard',
            'user' => [
                'username' => $user->username,
                'email' => $user->email,
                'role' => $user->role,
                'last_login_at' => $user->lastLoginAt?->format('Y-m-d H:i \U\T\C'),
            ],
        ]);
    }

    private function loginForm(): PanelResponse
    {
        if ($this->auth === null) {
            return $this->databaseUnavailable();
        }

        if ($this->session->isAuthenticated()) {
            return PanelResponse::redirect('/');
        }

        if (!$this->auth->hasAccounts()) {
            return PanelResponse::redirect('/setup');
        }

        return $this->render('login.html.twig', [
            'title' => 'Sign in',
            'login_value' => '',
            'error' => null,
            'show_setup' => false,
        ]);
    }

    /**
     * @param array<string, mixed> $post
     */
    private function login(array $post, ?string $ipAddress): PanelResponse
    {
        if ($this->auth === null) {
            return $this->databaseUnavailable();
        }

        $login = trim(self::string($post['login'] ?? null) ?? '');
        $password = self::string($post['password'] ?? null) ?? '';

        if (!$this->csrfAccepts($post)) {
            return $this->render('login.html.twig', [
                'title' => 'Sign in',
                'login_value' => $login,
                'error' => Csrf::failureMessage(),
                'show_setup' => !$this->auth->hasAccounts(),
            ], 400);
        }

        if (!$this->auth->hasAccounts()) {
            return PanelResponse::redirect('/setup');
        }

        $result = $this->auth->attempt($login, $password);

        if ($result->isSuccess() && $result->user !== null) {
            $this->session->login($result->user);
            $this->events?->loginSucceeded($result->user->id, $result->user->username, $ipAddress);

            return PanelResponse::redirect('/', 303);
        }

        $locked = $result->isLocked();
        $this->events?->loginFailed($login, $ipAddress, $locked);

        return $this->render('login.html.twig', [
            'title' => 'Sign in',
            'login_value' => $login,
            'error' => $locked
                ? sprintf(
                    'Too many failed attempts. Try again in %d minute(s).',
                    $result->minutesRemaining($this->auth->now()),
                )
                : 'Those credentials did not match our records.',
            'show_setup' => false,
        ], $locked ? 429 : 401);
    }

    private function setupForm(): PanelResponse
    {
        if ($this->auth === null) {
            return $this->databaseUnavailable();
        }

        if ($this->auth->hasAccounts()) {
            return $this->notFound('/setup');
        }

        return $this->render('setup.html.twig', [
            'title' => 'Create the first account',
            'username' => '',
            'email' => '',
            'errors' => [],
        ]);
    }

    /**
     * @param array<string, mixed> $post
     */
    private function setup(array $post, ?string $ipAddress): PanelResponse
    {
        if ($this->auth === null) {
            return $this->databaseUnavailable();
        }

        if ($this->auth->hasAccounts()) {
            return $this->notFound('/setup');
        }

        $usernameInput = trim(self::string($post['username'] ?? null) ?? '');
        $emailInput = trim(self::string($post['email'] ?? null) ?? '');
        $password = self::string($post['password'] ?? null) ?? '';
        $confirmed = self::string($post['password_confirmation'] ?? null) ?? '';

        if (!$this->csrfAccepts($post)) {
            return $this->render('setup.html.twig', [
                'title' => 'Create the first account',
                'username' => $usernameInput,
                'email' => $emailInput,
                'errors' => [Csrf::failureMessage()],
            ], 400);
        }

        $errors = [];
        $username = null;
        $email = null;

        try {
            $username = AccountValidator::assertUsername($usernameInput);
        } catch (InvalidArgumentException $exception) {
            $errors[] = $exception->getMessage();
        }

        try {
            $email = AccountValidator::assertEmail($emailInput);
        } catch (InvalidArgumentException $exception) {
            $errors[] = $exception->getMessage();
        }

        foreach (PasswordPolicy::problems($password, $usernameInput, $emailInput) as $problem) {
            $errors[] = 'Password: ' . $problem . '.';
        }

        if ($password !== $confirmed) {
            $errors[] = 'The two passwords do not match.';
        }

        if ($errors !== [] || $username === null || $email === null) {
            return $this->render('setup.html.twig', [
                'title' => 'Create the first account',
                'username' => $usernameInput,
                'email' => $emailInput,
                'errors' => $errors,
            ], 422);
        }

        try {
            $user = $this->auth->createFirstAccount($username, $email, $password);
        } catch (InvalidArgumentException | PDOException $exception) {
            return $this->render('setup.html.twig', [
                'title' => 'Create the first account',
                'username' => $usernameInput,
                'email' => $emailInput,
                'errors' => [$exception instanceof PDOException
                    ? 'That username or e-mail address is already in use.'
                    : $exception->getMessage()],
            ], 422);
        }

        $this->session->login($user);
        $this->events?->record(
            'auth.setup',
            'The first administrator account was created from the setup wizard.',
            ['username' => $user->username],
            $user->id,
            $ipAddress,
        );

        return PanelResponse::redirect('/', 303);
    }
    /**
     * @param array<string, mixed> $post
     */
    private function logout(array $post): PanelResponse
    {
        if (!$this->csrfAccepts($post)) {
            return $this->render('error.html.twig', [
                'title' => 'Sign out failed',
                'message' => Csrf::failureMessage(),
            ], 400);
        }

        $username = $this->session->username() ?? '';
        $userId = $this->session->userId();
        $this->session->logout();

        if ($userId !== null) {
            $this->events?->record('auth.logout', sprintf('User "%s" signed out.', $username), [], $userId);
        }

        return PanelResponse::redirect('/login', 303);
    }

    private function health(): PanelResponse
    {
        return PanelResponse::json([
            'status' => 'ok',
            'version' => $this->status->version,
            'php' => $this->status->phpVersion,
            'hostname' => $this->status->hostname,
            'configured' => $this->status->configured,
            'database' => $this->status->database,
            'panel_domain' => $this->status->panelDomain,
            'time' => gmdate('c'),
        ]);
    }

    private function notFound(string $path): PanelResponse
    {
        return $this->render('error.html.twig', [
            'title' => 'Not found',
            'message' => sprintf('No panel page is registered at "%s".', $path),
        ], 404);
    }

    private function databaseUnavailable(): PanelResponse
    {
        return $this->render('error.html.twig', [
            'title' => 'Panel database unavailable',
            'message' => 'The panel cannot reach its MariaDB database, so sign-in is disabled. '
                . 'Check /opt/openhosting/shared/.env and run "sudo ohctl db:check".',
        ], 503);
    }

    /**
     * @param list<string> $allowed
     */
    private function methodNotAllowed(array $allowed): PanelResponse
    {
        return $this->render('error.html.twig', [
            'title' => 'Method not allowed',
            'message' => sprintf('This page only answers: %s.', implode(', ', $allowed)),
        ], 405, ['Allow' => implode(', ', $allowed)]);
    }

    /**
     * @param array<string, mixed> $post
     */
    private function csrfAccepts(array $post): bool
    {
        return Csrf::isValid($this->session, self::string($post[Csrf::FIELD] ?? null));
    }

    /**
     * @param array<string, mixed> $context
     * @param array<string, string> $headers
     */
    private function render(string $template, array $context, int $status = 200, array $headers = []): PanelResponse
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
    private function context(array $context): array
    {
        return $context + [
            'status' => $this->status->toContext(),
            'user' => null,
            'csrf' => $this->session->csrfToken(),
            'flash' => $this->session->consumeFlash(),
        ];
    }

    private static function path(string $uri): string
    {
        $path = parse_url($uri, PHP_URL_PATH);

        if (!is_string($path) || $path === '' || $path === '/') {
            return '/';
        }

        return rtrim($path, '/');
    }

    private static function string(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }
}
