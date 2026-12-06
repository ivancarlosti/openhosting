<?php

declare(strict_types=1);

namespace OpenHosting\Panel;

use InvalidArgumentException;
use OpenHosting\Auth\AuthService;
use OpenHosting\Auth\Csrf;
use OpenHosting\Auth\EventLog;
use OpenHosting\Auth\Session;
use OpenHosting\Auth\User;
use OpenHosting\Site\LinuxUser;
use OpenHosting\Site\SiteCatalog;
use OpenHosting\Site\SitePassword;
use OpenHosting\Site\SiteSummary;
use OpenHosting\Support\DomainValidator;
use OpenHosting\System\CommandResult;
use OpenHosting\System\PrivilegedRunner;
use OpenHosting\System\SudoOhctl;

/**
 * Site management for the panel: list, create, detail, change, suspend, resume
 * and delete.
 *
 * This controller never touches the system itself. Every mutation is an `ohctl`
 * command handed to `PrivilegedRunner`, which is the *same* code path the
 * operator uses over SSH: one implementation of provisioning, one set of
 * validations, and the sudoers entry stays the only route to root. That also
 * keeps this class honest - it can only do what the CLI can do.
 *
 * `handle()` returns null for a path it does not own, so `FrontController` keeps
 * the "everything else is a 404" rule in one place.
 */
final class SiteController
{
    /** Roles that may read and change sites. */
    public const MANAGER_ROLES = ['admin', 'site-manager'];

    /** @var list<string> */
    private const READ_METHODS = ['GET', 'HEAD'];

    /** @var list<string> */
    private const ACTIONS = ['update', 'suspend', 'resume', 'delete'];

    public function __construct(
        private readonly View $view,
        private readonly SiteCatalog $catalog,
        private readonly PrivilegedRunner $privileged,
        private readonly ?AuthService $auth,
        private readonly Session $session,
        private readonly ?EventLog $events = null,
    ) {
    }

    /**
     * @param array<string, mixed> $post
     */
    public function handle(string $method, string $path, array $post = [], ?string $ipAddress = null): ?PanelResponse
    {
        if ($path !== '/sites' && !str_starts_with($path, '/sites/')) {
            return null;
        }

        $method = strtoupper($method);
        $segments = array_values(array_filter(
            explode('/', $path),
            static fn (string $segment): bool => $segment !== '',
        ));
        $count = count($segments);

        $user = $this->user();

        if ($this->auth === null) {
            // Without the database there is no session and no role check, so the
            // failure is explained here instead of sending the operator to login.
            return $this->view->databaseUnavailable();
        }

        if ($user === null) {
            return PanelResponse::redirect($this->auth->hasAccounts() ? '/login' : '/setup');
        }

        if (!in_array($user->role, self::MANAGER_ROLES, true)) {
            return $this->view->forbidden(sprintf(
                'Your account role "%s" may not manage sites; ask an administrator for the site-manager role.',
                $user->role,
            ));
        }

        if ($count === 1) {
            return in_array($method, self::READ_METHODS, true)
                ? $this->index($user)
                : $this->view->methodNotAllowed(self::READ_METHODS);
        }

        if ($count === 2 && $segments[1] === 'new') {
            return in_array($method, self::READ_METHODS, true)
                ? $this->newSite($user)
                : $this->view->methodNotAllowed(self::READ_METHODS);
        }

        if ($count === 2) {
            return in_array($method, self::READ_METHODS, true)
                ? $this->show($user, $segments[1])
                : $this->view->methodNotAllowed(self::READ_METHODS);
        }

        if ($count === 3 && $segments[1] === 'new') {
            if ($segments[2] !== 'php') {
                return null;
            }

            if ($method === 'POST') {
                return $this->create($user, $post, $ipAddress);
            }

            return in_array($method, self::READ_METHODS, true)
                ? $this->newPhpForm($user)
                : $this->view->methodNotAllowed(['POST']);
        }

        if ($count === 3) {
            if (!in_array($segments[2], self::ACTIONS, true)) {
                return null;
            }

            if ($method !== 'POST') {
                return $this->view->methodNotAllowed(['POST']);
            }

            return $this->act($user, $segments[1], $segments[2], $post, $ipAddress);
        }

        return null;
    }

    private function index(User $user): PanelResponse
    {
        return $this->view->render('sites.html.twig', $this->page($user, [
            'title' => 'Sites',
            'sites' => array_map(
                static fn (SiteSummary $site): array => $site->toContext(),
                $this->catalog->all(),
            ),
        ]));
    }

    private function newSite(User $user): PanelResponse
    {
        return $this->view->render('sites-new.html.twig', $this->page($user, [
            'title' => 'New site',
        ]));
    }

    private function show(User $user, string $domain): PanelResponse
    {
        $site = $this->findSite($domain);

        if ($site === null) {
            return $this->view->notFound('/sites/' . $domain);
        }

        return $this->renderSite($user, $site);
    }

    /**
     * @param array<string, mixed> $post
     */
    private function create(User $user, array $post, ?string $ipAddress): PanelResponse
    {
        $values = $this->createValues($post);

        if (!$this->csrfAccepts($post)) {
            return $this->newPhpForm($user, $values, [Csrf::failureMessage()], 400);
        }

        $errors = [];

        try {
            $domain = DomainValidator::assertDomain($values['domain']);
        } catch (InvalidArgumentException $exception) {
            $domain = null;
            $errors[] = $exception->getMessage();
        }

        try {
            $siteUser = $values['site_user'] === ''
                ? DomainValidator::siteUserFromDomain($values['domain'])
                : DomainValidator::assertSiteUser($values['site_user']);
        } catch (InvalidArgumentException $exception) {
            $siteUser = null;
            $errors[] = $exception->getMessage();
        }

        try {
            $phpVersion = DomainValidator::assertPhpVersion(
                $values['php'] === '' ? DomainValidator::DEFAULT_PHP : $values['php'],
            );
        } catch (InvalidArgumentException $exception) {
            $phpVersion = null;
            $errors[] = $exception->getMessage();
        }

        try {
            $rootDirectory = DomainValidator::assertRootDirectory(
                $values['root_directory'] === '' ? DomainValidator::DEFAULT_ROOT_DIRECTORY : $values['root_directory'],
            );
        } catch (InvalidArgumentException $exception) {
            $rootDirectory = null;
            $errors[] = $exception->getMessage();
        }

        $password = null;

        if ($values['site_user_password'] !== '') {
            try {
                $password = DomainValidator::assertSiteUserPassword($values['site_user_password'], $siteUser);
            } catch (InvalidArgumentException $exception) {
                $errors[] = $exception->getMessage();
            }
        }

        $keys = $this->publicKeys($values['ssh_key'], $errors);

        if ($domain !== null && $this->catalog->find($domain) !== null) {
            // The CLI would rewrite the pool and the vhost of the existing site;
            // a second create is never what the operator meant.
            $errors[] = sprintf('%s is already managed by this panel; open it to change its settings.', $domain);
        }

        if (
            $errors !== []
            || $domain === null
            || $siteUser === null
            || $phpVersion === null
            || $rootDirectory === null
        ) {
            return $this->newPhpForm($user, $values, $errors, 422);
        }

        $arguments = [
            '--domain=' . $domain,
            '--site-user=' . $siteUser,
            '--php=' . $phpVersion,
            '--root-directory=' . $rootDirectory,
        ];

        if (!$values['http3']) {
            $arguments[] = '--no-http3';
        }

        if ($password !== null) {
            // The password travels on stdin: argv is readable by every local user
            // through "ps", and this one belongs to an account that will exist.
            $arguments[] = '--site-user-password-stdin';
        }

        foreach ($keys as $key) {
            $arguments[] = '--ssh-key=' . $key;
        }

        $result = $this->privileged->run(
            'site:add:php',
            $arguments,
            $password === null ? null : $password . "\n",
        );

        if (!$result->successful()) {
            $this->events?->record(
                'site.add.failed',
                sprintf('Creating %s from the panel failed.', $domain),
                ['domain' => $domain, 'exit_code' => $result->exitCode],
                $user->id,
                $ipAddress,
                'warning',
            );

            return $this->newPhpForm($user, $values, [$this->failure('create', $domain, $result)], 502);
        }

        $this->events?->record(
            'site.add',
            sprintf('Site %s was created from the panel by "%s".', $domain, $user->username),
            ['domain' => $domain, 'site_user' => $siteUser, 'php_version' => $phpVersion],
            $user->id,
            $ipAddress,
        );

        $site = $this->catalog->find($domain);

        if ($site === null) {
            // The site works; only the row is missing, and the CLI printed the
            // same warning. Sending the operator to the list is more honest than
            // rendering a detail page for a site the panel cannot read.
            $this->session->flash(
                'warning',
                sprintf('The site %s was created, but its row is not in the panel database yet; check the ohctl output.', $domain),
            );

            return PanelResponse::redirect('/sites', 303);
        }

        // No redirect: the generated password is rendered exactly once, and a
        // flash would keep it in the session instead.
        return $this->renderSite($user, $site, [], 201, [
            'credentials' => ['site_user' => $siteUser, 'password' => $password],
        ]);
    }

    /**
     * @param array<string, mixed> $post
     */
    private function act(User $user, string $domain, string $action, array $post, ?string $ipAddress): PanelResponse
    {
        $site = $this->findSite($domain);

        if ($site === null) {
            return $this->view->notFound('/sites/' . $domain);
        }

        if (!$this->csrfAccepts($post)) {
            return $this->renderSite($user, $site, [Csrf::failureMessage()], 400);
        }

        return match ($action) {
            'update' => $this->update($user, $site, $post, $ipAddress),
            'suspend' => $this->setSuspended($user, $site, true, $ipAddress),
            'resume' => $this->setSuspended($user, $site, false, $ipAddress),
            default => $this->delete($user, $site, $post, $ipAddress),
        };
    }

    /**
     * @param array<string, mixed> $post
     */
    private function update(User $user, SiteSummary $site, array $post, ?string $ipAddress): PanelResponse
    {
        $errors = [];
        $phpVersion = $site->phpVersion;
        $rootDirectory = $site->rootDirectory;

        try {
            $phpVersion = DomainValidator::assertPhpVersion($this->string($post['php'] ?? null) ?? $site->phpVersion);
        } catch (InvalidArgumentException $exception) {
            $errors[] = $exception->getMessage();
        }

        try {
            $rootDirectory = DomainValidator::assertRootDirectory(
                $this->string($post['root_directory'] ?? null) ?? $site->rootDirectory,
            );
        } catch (InvalidArgumentException $exception) {
            $errors[] = $exception->getMessage();
        }

        // The form always submits the checkbox state, so a missing field is "off"
        // rather than "unchanged": that is the only reading an operator expects.
        $http3 = ($post['http3'] ?? null) === '1';

        if ($errors !== []) {
            return $this->renderSite($user, $site, $errors, 422);
        }

        if ($phpVersion === $site->phpVersion && $rootDirectory === $site->rootDirectory && $http3 === $site->http3) {
            $this->session->flash('info', sprintf('Nothing changed for %s.', $site->domain));

            return PanelResponse::redirect('/sites/' . $site->domain, 303);
        }

        $result = $this->privileged->run('site:update:php', [
            '--domain=' . $site->domain,
            '--php=' . $phpVersion,
            '--root-directory=' . $rootDirectory,
            $http3 ? '--http3' : '--no-http3',
        ]);

        if (!$result->successful()) {
            return $this->renderSite($user, $site, [$this->failure('change', $site->domain, $result)], 502);
        }

        $this->events?->record(
            'site.update',
            sprintf('Site %s was changed from the panel by "%s".', $site->domain, $user->username),
            [
                'domain' => $site->domain,
                'php_version' => $phpVersion,
                'previous_php_version' => $site->phpVersion,
                'root_directory' => $rootDirectory,
                'http3' => $http3,
            ],
            $user->id,
            $ipAddress,
        );

        $this->session->flash('info', sprintf('%s now runs PHP %s.', $site->domain, $phpVersion));

        return PanelResponse::redirect('/sites/' . $site->domain, 303);
    }

    private function setSuspended(User $user, SiteSummary $site, bool $suspend, ?string $ipAddress): PanelResponse
    {
        $result = $this->privileged->run(
            $suspend ? 'site:suspend' : 'site:resume',
            ['--domain=' . $site->domain],
        );

        if (!$result->successful()) {
            return $this->renderSite(
                $user,
                $site,
                [$this->failure($suspend ? 'suspend' : 'resume', $site->domain, $result)],
                502,
            );
        }

        $this->events?->record(
            $suspend ? 'site.suspend' : 'site.resume',
            sprintf('Site %s was %s from the panel by "%s".', $site->domain, $suspend ? 'suspended' : 'resumed', $user->username),
            ['domain' => $site->domain],
            $user->id,
            $ipAddress,
        );

        $this->session->flash(
            'info',
            sprintf('%s is now %s.', $site->domain, $suspend ? 'suspended' : 'active again'),
        );

        return PanelResponse::redirect('/sites/' . $site->domain, 303);
    }

    /**
     * @param array<string, mixed> $post
     */
    private function delete(User $user, SiteSummary $site, array $post, ?string $ipAddress): PanelResponse
    {
        $typed = trim($this->string($post['confirm_domain'] ?? null) ?? '');
        $keepSiteUser = ($post['delete_site_user'] ?? null) !== '1';

        if ($typed !== $site->domain) {
            return $this->renderSite($user, $site, [sprintf(
                'Type "%s" in the confirmation field to delete the site.',
                $site->domain,
            )], 422);
        }

        $sharedBy = $this->catalog->countForSiteUser($site->siteUser);

        if (!$keepSiteUser && $sharedBy > 1) {
            // The account is the home directory of every site it owns; deleting
            // it would take the other sites' files with it.
            return $this->renderSite($user, $site, [sprintf(
                'The site user "%s" also owns %d other site(s); delete those first, or delete this site and keep the account.',
                $site->siteUser,
                $sharedBy - 1,
            )], 422);
        }

        $arguments = ['--domain=' . $site->domain, '--force'];

        if (!$keepSiteUser) {
            $arguments[] = '--delete-site-user';
        }

        $result = $this->privileged->run('site:delete', $arguments);

        if (!$result->successful()) {
            return $this->renderSite($user, $site, [$this->failure('delete', $site->domain, $result)], 502);
        }

        $this->events?->record(
            'site.delete',
            sprintf('Site %s was deleted from the panel by "%s".', $site->domain, $user->username),
            ['domain' => $site->domain, 'site_user' => $site->siteUser, 'site_user_deleted' => !$keepSiteUser],
            $user->id,
            $ipAddress,
            'warning',
        );

        $this->session->flash(
            'info',
            $keepSiteUser
                ? sprintf('Site %s was deleted; the site user "%s" was kept.', $site->domain, $site->siteUser)
                : sprintf('Site %s and the site user "%s" were deleted.', $site->domain, $site->siteUser),
        );

        return PanelResponse::redirect('/sites', 303);
    }

    /**
     * @param array<string, mixed> $values
     * @param list<string>         $errors
     */
    private function newPhpForm(User $user, array $values = [], array $errors = [], int $status = 200): PanelResponse
    {
        return $this->view->render('site-new-php.html.twig', $this->page($user, [
            'title' => 'New PHP site',
            'php_versions' => DomainValidator::PHP_VERSIONS,
            'values' => $values + [
                'domain' => '',
                'site_user' => '',
                // No JavaScript in the panel, so the suggestion is generated here
                // and rendered into the form for the operator to copy.
                'site_user_password' => SitePassword::suggest(),
                'php' => DomainValidator::DEFAULT_PHP,
                'root_directory' => DomainValidator::DEFAULT_ROOT_DIRECTORY,
                'http3' => true,
                'ssh_key' => '',
            ],
            'password_length' => DomainValidator::MIN_PASSWORD_LENGTH,
            'errors' => $errors,
        ]), $status);
    }

    /**
     * @param list<string>         $errors
     * @param array<string, mixed> $extra
     */
    private function renderSite(User $user, SiteSummary $site, array $errors = [], int $status = 200, array $extra = []): PanelResponse
    {
        return $this->view->render('site.html.twig', $this->page($user, $extra + [
            'title' => $site->domain,
            'site' => $site->toContext(),
            'errors' => $errors,
            'php_versions' => DomainValidator::PHP_VERSIONS,
            'shared_by' => $this->catalog->countForSiteUser($site->siteUser),
        ]), $status);
    }

    private function findSite(string $domain): ?SiteSummary
    {
        try {
            return $this->catalog->find(DomainValidator::assertDomain($domain));
        } catch (InvalidArgumentException) {
            // A path segment that cannot be a domain is not a site page, which is
            // friendlier than a 422 for a typo in the address bar.
            return null;
        }
    }

    /**
     * @param array<string, mixed> $post
     *
     * @return array{
     *     domain: string,
     *     site_user: string,
     *     site_user_password: string,
     *     php: string,
     *     root_directory: string,
     *     http3: bool,
     *     ssh_key: string
     * }
     */
    private function createValues(array $post): array
    {
        return [
            'domain' => trim($this->string($post['domain'] ?? null) ?? ''),
            'site_user' => trim($this->string($post['site_user'] ?? null) ?? ''),
            'site_user_password' => $this->string($post['site_user_password'] ?? null) ?? '',
            'php' => trim($this->string($post['php'] ?? null) ?? ''),
            'root_directory' => trim($this->string($post['root_directory'] ?? null) ?? ''),
            'http3' => ($post['http3'] ?? null) === '1',
            'ssh_key' => $this->string($post['ssh_key'] ?? null) ?? '',
        ];
    }

    /**
     * One key per line; blank lines and `#` comments are ignored so a whole
     * `authorized_keys` file can be pasted.
     *
     * @param list<string> $errors
     *
     * @return list<string>
     */
    private function publicKeys(string $input, array &$errors): array
    {
        $keys = [];

        foreach (preg_split('/\R/', $input) ?: [] as $line) {
            $line = trim($line);

            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }

            if (!LinuxUser::isValidPublicKey($line)) {
                $errors[] = sprintf('"%s" is not a valid OpenSSH public key.', mb_substr($line, 0, 40));
                continue;
            }

            $keys[] = $line;
        }

        return $keys;
    }

    /**
     * Turn a failed `ohctl` run into something an operator can act on: the two
     * failures that actually happen are "sudo refused" and "it timed out".
     */
    private function failure(string $action, string $domain, CommandResult $result): string
    {
        if ($result->exitCode === SudoOhctl::TIMEOUT_EXIT_CODE) {
            return sprintf(
                'Changing %s did not finish within %d seconds and was stopped, so it may be half done: check "nginx -t", the php-fpm pools and the site user before retrying.',
                $domain,
                SudoOhctl::DEFAULT_TIMEOUT,
            );
        }

        $text = $result->output . "\n" . $result->errorOutput;

        if (preg_match('/(not allowed|a password is required|not in the sudoers)/i', $text) === 1) {
            return sprintf(
                'The panel may not run "ohctl" through sudo (%s). Check the sudoers entry in /etc/sudoers.d/openhosting.',
                $result->describe(),
            );
        }

        return sprintf('Unable to %s %s (%s).', $action, $domain, $result->describe());
    }

    /**
     * @param array<string, mixed> $post
     */
    private function csrfAccepts(array $post): bool
    {
        return Csrf::isValid($this->session, $this->string($post[Csrf::FIELD] ?? null));
    }

    private function user(): ?User
    {
        $userId = $this->session->userId();

        return $userId === null ? null : $this->auth?->user($userId);
    }

    /**
     * The signed-in account as the layout renders it. `sites` pages need it as
     * much as the dashboard does, or the header silently loses the sign-out link.
     *
     * @param array<string, mixed> $context
     *
     * @return array<string, mixed>
     */
    private function page(User $user, array $context): array
    {
        return $context + [
            'user' => [
                'username' => $user->username,
                'email' => $user->email,
                'role' => $user->role,
                'last_login_at' => $user->lastLoginAt?->format('Y-m-d H:i \U\T\C'),
            ],
        ];
    }

    private function string(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }
}
