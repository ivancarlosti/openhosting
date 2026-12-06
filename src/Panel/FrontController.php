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
use OpenHosting\Auth\User;
use OpenHosting\Site\SiteCatalog;
use PDOException;
use Throwable;
use Twig\Environment;

/**
 * The panel router.
 *
 * A deliberately small surface - the sign-in shell plus the site pages it
 * delegates to `SiteController` - because the panel talks to the system only
 * through `ohctl`: the installer can verify the shell, the operator can create
 * the first administrator, and site management is the CLI's own code path.
 *
 * Rules that matter:
 *  * `/setup` exists only while the `users` table is empty (404 afterwards),
 *  * every mutation requires the CSRF token from the current session,
 *  * a sign-in failure says the same thing for "no such user" and "wrong
 *    password", and says nothing about a disabled account,
 *  * an unsupported method gets 405 + `Allow`, not a 404,
 *  * `/sites*` belongs to `SiteController`, which is asked before the routes
 *    below so its own 405s and its own `/sites` rules always win.
 */
final class FrontController
{
    public const ROUTES = ['/', '/health', '/login', '/logout', '/setup', '/sites', '/account/2fa'];

    private const READ_METHODS = ['GET', 'HEAD'];

    private readonly View $view;

    /**
     * @param SiteController|null $sites   site pages, when the panel can reach its database
     * @param SiteCatalog|null    $catalog site rows, for the dashboard counters
     */
    public function __construct(
        Environment $twig,
        private readonly PanelStatus $status,
        private readonly ?AuthService $auth,
        private readonly Session $session,
        private readonly ?EventLog $events = null,
        private readonly ?SiteController $sites = null,
        private readonly ?SiteCatalog $catalog = null,
    ) {
        $this->view = new View($twig, $status, $session);
    }

    /**
     * @param array<string, mixed> $post
     */
    public function handle(string $method, string $uri, array $post = [], ?string $ipAddress = null): PanelResponse
    {
        $path = self::path($uri);
        $method = strtoupper($method);

        // Before the method whitelist below: /sites has its own rules, including
        // 405 with an Allow header, and it decides those itself.
        $siteResponse = $this->sites?->handle($method, $path, $post, $ipAddress);

        if ($siteResponse !== null) {
            return $siteResponse;
        }

        if (!in_array($method, [...self::READ_METHODS, 'POST'], true)) {
            return $this->view->methodNotAllowed([...self::READ_METHODS, 'POST']);
        }

        $isPost = $method === 'POST';

        if ($path === '/health') {
            return $isPost ? $this->view->methodNotAllowed(self::READ_METHODS) : $this->health();
        }

        if ($path === '/logout') {
            return $isPost ? $this->logout($post) : $this->view->methodNotAllowed(['POST']);
        }

        if ($path === '/login') {
            return $isPost ? $this->login($post, $ipAddress) : $this->loginForm();
        }

        if ($path === '/setup') {
            return $isPost ? $this->setup($post, $ipAddress) : $this->setupForm();
        }

        if ($path === '/account/2fa') {
            return $isPost ? $this->accountTotp($post, $ipAddress) : $this->accountTotpForm();
        }

        if ($path === '/' || $path === '/index.php') {
            return $this->dashboard();
        }

        return $this->view->notFound($path);
    }

    private function dashboard(): PanelResponse
    {
        if ($this->auth === null) {
            return $this->view->databaseUnavailable();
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

        return $this->view->render('dashboard.html.twig', [
            'title' => 'Dashboard',
            'counts' => $this->counts($user),
            'user' => [
                'username' => $user->username,
                'email' => $user->email,
                'role' => $user->role,
                'last_login_at' => $user->lastLoginAt?->format('Y-m-d H:i \U\T\C'),
            ],
        ]);
    }

    /**
     * Site counters for the dashboard. A database that stops answering mid-request
     * must not blank the dashboard, so the list is read best effort.
     *
     * @return array{total: int, active: int, suspended: int}
     */
    private function counts(User $user): array
    {
        $counts = ['total' => 0, 'active' => 0, 'suspended' => 0];

        try {
            $sites = $user->role === 'admin'
                ? ($this->catalog?->all() ?? [])
                : ($this->catalog?->allForUser($user->id) ?? []);

            foreach ($sites as $site) {
                ++$counts['total'];

                if ($site->isActive()) {
                    ++$counts['active'];
                } elseif ($site->isSuspended()) {
                    ++$counts['suspended'];
                }
            }
        } catch (Throwable) {
            return ['total' => 0, 'active' => 0, 'suspended' => 0];
        }

        return $counts;
    }

    private function loginForm(): PanelResponse
    {
        if ($this->auth === null) {
            return $this->view->databaseUnavailable();
        }

        if ($this->session->isAuthenticated()) {
            return PanelResponse::redirect('/');
        }

        $pending = $this->session->pendingTwoFactorUserId();

        if ($pending !== null) {
            $user = $this->auth->user($pending);

            if ($user === null) {
                $this->session->clearPendingTwoFactor();

                return PanelResponse::redirect('/login');
            }

            return $this->totpForm($user);
        }

        if (!$this->auth->hasAccounts()) {
            return PanelResponse::redirect('/setup');
        }

        return $this->view->render('login.html.twig', [
            'title' => 'Sign in',
            'login_value' => '',
            'error' => null,
            'show_setup' => false,
            'totp_required' => false,
            'totp_user' => null,
        ]);
    }

    /**
     * @param array<string, mixed> $post
     */
    private function login(array $post, ?string $ipAddress): PanelResponse
    {
        if ($this->auth === null) {
            return $this->view->databaseUnavailable();
        }

        $pending = $this->session->pendingTwoFactorUserId();

        if ($pending !== null) {
            return $this->secondFactor($pending, $post, $ipAddress);
        }

        $login = trim(self::string($post['login'] ?? null) ?? '');
        $password = self::string($post['password'] ?? null) ?? '';

        if (!$this->csrfAccepts($post)) {
            return $this->view->render('login.html.twig', [
                'title' => 'Sign in',
                'login_value' => $login,
                'error' => Csrf::failureMessage(),
                'show_setup' => !$this->auth->hasAccounts(),
                'totp_required' => false,
                'totp_user' => null,
            ], 400);
        }

        if (!$this->auth->hasAccounts()) {
            return PanelResponse::redirect('/setup');
        }

        $result = $this->auth->attempt($login, $password);

        if ($result->isTotpRequired() && $result->user !== null) {
            // First factor accepted, but the account is not authenticated yet.
            $this->session->setPendingTwoFactor($result->user->id);

            return $this->totpForm($result->user);
        }

        if ($result->isSuccess() && $result->user !== null) {
            $this->session->login($result->user);
            $this->events?->loginSucceeded($result->user->id, $result->user->username, $ipAddress);

            return PanelResponse::redirect('/', 303);
        }

        $locked = $result->isLocked();
        $this->events?->loginFailed($login, $ipAddress, $locked);

        return $this->view->render('login.html.twig', [
            'title' => 'Sign in',
            'login_value' => $login,
            'error' => $locked
                ? sprintf(
                    'Too many failed attempts. Try again in %d minute(s).',
                    $result->minutesRemaining($this->auth->now()),
                )
                : 'Those credentials did not match our records.',
            'show_setup' => false,
            'totp_required' => false,
            'totp_user' => null,
        ], $locked ? 429 : 401);
    }

    /**
     * @param array<string, mixed> $post
     */
    private function secondFactor(int $userId, array $post, ?string $ipAddress): PanelResponse
    {
        $user = $this->auth?->user($userId);

        if ($user === null) {
            $this->session->clearPendingTwoFactor();

            return PanelResponse::redirect('/login');
        }

        if ($this->auth === null) {
            return $this->view->databaseUnavailable();
        }

        if (!$this->csrfAccepts($post)) {
            return $this->totpForm($user, Csrf::failureMessage(), 400);
        }

        $code = self::string($post['otp'] ?? null) ?? '';
        $result = $this->auth->verifyTotp($user, $code);

        if ($result->isSuccess()) {
            $this->session->login($user);
            $this->session->clearPendingTwoFactor();
            $this->events?->loginSucceeded($user->id, $user->username, $ipAddress);

            return PanelResponse::redirect('/', 303);
        }

        $locked = $result->isLocked();
        $this->events?->loginFailed($user->username, $ipAddress, $locked);

        return $this->totpForm(
            $user,
            $locked
                ? sprintf(
                    'Too many failed attempts. Try again in %d minute(s).',
                    $result->minutesRemaining($this->auth->now()),
                )
                : 'That code is not valid. Check the authenticator app and try again.',
            $locked ? 429 : 401,
        );
    }

    private function totpForm(User $user, ?string $error = null, int $status = 200): PanelResponse
    {
        return $this->view->render('login.html.twig', [
            'title' => 'Two-factor authentication',
            'login_value' => $user->username,
            'error' => $error,
            'show_setup' => false,
            'totp_required' => true,
            'totp_user' => $user->username,
        ], $status);
    }

    private function setupForm(): PanelResponse
    {
        if ($this->auth === null) {
            return $this->view->databaseUnavailable();
        }

        if ($this->auth->hasAccounts()) {
            return $this->view->notFound('/setup');
        }

        return $this->view->render('setup.html.twig', [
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
            return $this->view->databaseUnavailable();
        }

        if ($this->auth->hasAccounts()) {
            return $this->view->notFound('/setup');
        }

        $usernameInput = trim(self::string($post['username'] ?? null) ?? '');
        $emailInput = trim(self::string($post['email'] ?? null) ?? '');
        $password = self::string($post['password'] ?? null) ?? '';
        $confirmed = self::string($post['password_confirmation'] ?? null) ?? '';

        if (!$this->csrfAccepts($post)) {
            return $this->view->render('setup.html.twig', [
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
            return $this->view->render('setup.html.twig', [
                'title' => 'Create the first account',
                'username' => $usernameInput,
                'email' => $emailInput,
                'errors' => $errors,
            ], 422);
        }

        try {
            $user = $this->auth->createFirstAccount($username, $email, $password);
        } catch (InvalidArgumentException | PDOException $exception) {
            return $this->view->render('setup.html.twig', [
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

    private function accountTotpForm(): PanelResponse
    {
        $user = $this->accountUser();

        if ($user instanceof PanelResponse) {
            return $user;
        }

        if ($user->totpEnabled) {
            return $this->renderTotpAccount($user, true, null, []);
        }

        $secret = $this->session->pendingTotpSecret();

        if ($secret === null) {
            $secret = $this->auth?->newTotpSecret() ?? '';
            $this->session->setPendingTotpSecret($secret);
        }

        return $this->renderTotpAccount($user, false, $secret, []);
    }

    /**
     * @param array<string, mixed> $post
     */
    private function accountTotp(array $post, ?string $ipAddress): PanelResponse
    {
        $user = $this->accountUser();

        if ($user instanceof PanelResponse) {
            return $user;
        }

        if (!$this->csrfAccepts($post)) {
            return $this->renderTotpAccount($user, $user->totpEnabled, $this->session->pendingTotpSecret(), [Csrf::failureMessage()], 400);
        }

        $action = self::string($post['action'] ?? null) ?? '';

        if ($action === 'enable') {
            $secret = $this->session->pendingTotpSecret();

            if ($secret === null) {
                return $this->renderTotpAccount($user, false, null, ['The setup session expired; reload this page to start again.'], 422);
            }

            $code = self::string($post['otp'] ?? null) ?? '';

            if ($this->auth === null || !$this->auth->enableTotp($user->id, $secret, $code)) {
                return $this->renderTotpAccount($user, false, $secret, ['The code is not valid; check the authenticator app and try again.'], 422);
            }

            $this->session->clearPendingTotpSecret();
            $this->events?->record('auth.totp.enable', sprintf('TOTP enabled for "%s".', $user->username), [], $user->id, $ipAddress);
            $this->session->flash('info', 'Two-factor authentication is enabled.');

            return PanelResponse::redirect('/', 303);
        }

        if ($action === 'disable') {
            $password = self::string($post['password'] ?? null) ?? '';

            if ($this->auth === null || !$this->auth->disableTotp($user->id, $password)) {
                return $this->renderTotpAccount($user, true, null, ['The password is not correct.'], 422);
            }

            $this->events?->record('auth.totp.disable', sprintf('TOTP disabled for "%s".', $user->username), [], $user->id, $ipAddress, 'warning');
            $this->session->flash('info', 'Two-factor authentication is disabled.');

            return PanelResponse::redirect('/account/2fa', 303);
        }

        return $this->renderTotpAccount($user, $user->totpEnabled, $this->session->pendingTotpSecret(), ['Unknown action.'], 422);
    }

    private function accountUser(): User|PanelResponse
    {
        if ($this->auth === null) {
            return $this->view->databaseUnavailable();
        }

        $userId = $this->session->userId();

        if ($userId === null) {
            return PanelResponse::redirect($this->auth->hasAccounts() ? '/login' : '/setup');
        }

        $user = $this->auth->user($userId);

        if ($user === null) {
            $this->session->logout();

            return PanelResponse::redirect('/login');
        }

        return $user;
    }

    /**
     * @param list<string> $errors
     */
    private function renderTotpAccount(User $user, bool $enabled, ?string $secret, array $errors, int $status = 200): PanelResponse
    {
        $context = [
            'username' => $user->username,
            'email' => $user->email,
            'role' => $user->role,
            'last_login_at' => $user->lastLoginAt?->format('Y-m-d H:i \U\T\C'),
        ];

        return $this->view->render('account-2fa.html.twig', [
            'title' => 'Two-factor authentication',
            'account' => $context,
            'user' => $context,
            'totp_enabled' => $enabled,
            'totp_secret' => $enabled ? null : $secret,
            'totp_uri' => $enabled || $secret === null || $this->auth === null ? null : $this->auth->totpUri($user, $secret),
            'errors' => $errors,
        ], $status);
    }

    /**
     * @param array<string, mixed> $post
     */
    private function logout(array $post): PanelResponse
    {
        if (!$this->csrfAccepts($post)) {
            return $this->view->render('error.html.twig', [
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

    /**
     * @param array<string, mixed> $post
     */
    private function csrfAccepts(array $post): bool
    {
        return Csrf::isValid($this->session, self::string($post[Csrf::FIELD] ?? null));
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
