<?php

declare(strict_types=1);

namespace OpenHosting\Panel;

use InvalidArgumentException;
use OpenHosting\Auth\AuthService;
use OpenHosting\Auth\Csrf;
use OpenHosting\Auth\EventLog;
use OpenHosting\Auth\Session;
use OpenHosting\Auth\User;
use OpenHosting\Cron\CronManager;
use OpenHosting\Database\DatabaseManager;
use OpenHosting\Site\LinuxUser;
use OpenHosting\Site\SiteCatalog;
use OpenHosting\Site\SitePassword;
use OpenHosting\Site\SiteSummary;
use OpenHosting\Site\SiteType;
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
    private const ACTIONS = ['update', 'update-app', 'suspend', 'resume', 'delete', 'databases', 'databases-delete', 'ssl', 'crons', 'crons-delete'];

    public function __construct(
        private readonly View $view,
        private readonly SiteCatalog $catalog,
        private readonly PrivilegedRunner $privileged,
        private readonly ?AuthService $auth,
        private readonly Session $session,
        private readonly ?EventLog $events = null,
        private readonly ?DatabaseManager $databases = null,
        private readonly ?CronManager $crons = null,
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
            $type = strtolower($segments[2]);

            if (!in_array($type, SiteType::ALL, true)) {
                return null;
            }

            if ($method === 'POST') {
                return $type === SiteType::PHP
                    ? $this->create($user, $post, $ipAddress)
                    : $this->createTyped($user, $type, $post, $ipAddress);
            }

            return in_array($method, self::READ_METHODS, true)
                ? $this->newTypeForm($user, $type)
                : $this->view->methodNotAllowed(['POST']);
        }

        if ($count === 3 && $segments[2] === 'vhost') {
            if (in_array($method, self::READ_METHODS, true)) {
                return $this->vhostForm($user, $segments[1]);
            }

            if ($method === 'POST') {
                return $this->saveVhost($user, $segments[1], $post, $ipAddress);
            }

            return $this->view->methodNotAllowed(['GET', 'HEAD', 'POST']);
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
        $sites = $user->role === 'admin'
            ? $this->catalog->all()
            : $this->catalog->allForUser($user->id);

        return $this->view->render('sites.html.twig', $this->page($user, [
            'title' => 'Sites',
            'sites' => array_map(
                static fn (SiteSummary $site): array => $site->toContext(),
                $sites,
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

        if ($this->isScoped($user) && !$this->catalog->canManage($user->id, $domain)) {
            return $this->view->forbidden(sprintf(
                'The site %s is not assigned to your account; ask an administrator to assign it.',
                $domain,
            ));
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

        $this->assignToManager($user, $site);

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

        if ($this->isScoped($user) && !$this->catalog->canManage($user->id, $domain)) {
            return $this->view->forbidden(sprintf(
                'The site %s is not assigned to your account; ask an administrator to assign it.',
                $domain,
            ));
        }

        if (!$this->csrfAccepts($post)) {
            return $this->renderSite($user, $site, [Csrf::failureMessage()], 400);
        }

        return match ($action) {
            'update' => $this->update($user, $site, $post, $ipAddress),
            'update-app' => $this->updateApplication($user, $site, $post, $ipAddress),
            'suspend' => $this->setSuspended($user, $site, true, $ipAddress),
            'resume' => $this->setSuspended($user, $site, false, $ipAddress),
            'databases' => $this->createDatabase($user, $site, $post, $ipAddress),
            'databases-delete' => $this->deleteDatabase($user, $site, $post, $ipAddress),
            'ssl' => $this->installCertificate($user, $site, $post, $ipAddress),
            'crons' => $this->createCron($user, $site, $post, $ipAddress),
            'crons-delete' => $this->deleteCron($user, $site, $post, $ipAddress),
            default => $this->delete($user, $site, $post, $ipAddress),
        };
    }

    /**
     * @param array<string, mixed> $post
     */
    private function createDatabase(User $user, SiteSummary $site, array $post, ?string $ipAddress): PanelResponse
    {
        $name = trim($this->string($post['db_name'] ?? null) ?? '');
        $name = $name === '' ? DatabaseManager::defaultName($site->domain) : $name;
        $username = trim($this->string($post['db_user'] ?? null) ?? '');
        $username = $username === '' ? $name : $username;
        $password = DatabaseManager::generatePassword();
        $arguments = [
            '--domain=' . $site->domain,
            '--name=' . $name,
            '--user=' . $username,
            '--password-stdin',
        ];

        $result = $this->privileged->run('db:add', $arguments, $password . "\n");

        if (!$result->successful()) {
            return $this->renderSite($user, $site, [$this->failure('create a database for', $site->domain, $result)], 502);
        }

        $this->events?->record(
            'database.add',
            sprintf('A database was created for %s from the panel by "%s".', $site->domain, $user->username),
            ['domain' => $site->domain, 'database' => $name === '' ? null : $name],
            $user->id,
            $ipAddress,
        );

        return $this->renderSite($user, $site, [], 201, [
            'database_credentials' => [
                'name' => $name,
                'username' => $username,
                'password' => $password,
            ],
        ]);
    }

    /**
     * @param array<string, mixed> $post
     */
    private function deleteDatabase(User $user, SiteSummary $site, array $post, ?string $ipAddress): PanelResponse
    {
        $name = trim($this->string($post['database'] ?? null) ?? '');

        if ($name === '') {
            return $this->renderSite($user, $site, ['Choose the database to drop.'], 422);
        }

        $result = $this->privileged->run('db:delete', ['--name=' . $name, '--force']);

        if (!$result->successful()) {
            return $this->renderSite($user, $site, [$this->failure('drop the database', $name, $result)], 502);
        }

        $this->events?->record(
            'database.delete',
            sprintf('Database %s was dropped from the panel by "%s".', $name, $user->username),
            ['domain' => $site->domain, 'database' => $name],
            $user->id,
            $ipAddress,
            'warning',
        );

        $this->session->flash('info', sprintf('Database %s was dropped.', $name));

        return PanelResponse::redirect('/sites/' . $site->domain, 303);
    }

    /**
     * @param array<string, mixed> $post
     */
    private function createCron(User $user, SiteSummary $site, array $post, ?string $ipAddress): PanelResponse
    {
        $schedule = trim($this->string($post['schedule'] ?? null) ?? '');
        $command = trim($this->string($post['command'] ?? null) ?? '');
        $description = trim($this->string($post['description'] ?? null) ?? '');

        if ($schedule === '' || $command === '') {
            return $this->renderSite($user, $site, ['A cron job needs a schedule and a command.'], 422);
        }

        $arguments = [
            '--domain=' . $site->domain,
            '--schedule=' . $schedule,
            '--command=' . $command,
            '--description=' . $description,
        ];
        $result = $this->privileged->run('cron:add', $arguments);

        if (!$result->successful()) {
            return $this->renderSite($user, $site, [$this->failure('add a cron job to', $site->domain, $result)], 502);
        }

        $this->events?->record(
            'cron.add',
            sprintf('A cron job was added to %s from the panel by "%s".', $site->domain, $user->username),
            ['domain' => $site->domain, 'schedule' => $schedule],
            $user->id,
            $ipAddress,
        );

        $this->session->flash('info', sprintf('Cron job installed for %s.', $site->domain));

        return PanelResponse::redirect('/sites/' . $site->domain, 303);
    }

    /**
     * @param array<string, mixed> $post
     */
    private function deleteCron(User $user, SiteSummary $site, array $post, ?string $ipAddress): PanelResponse
    {
        $id = trim($this->string($post['cron_id'] ?? null) ?? '');

        if (!ctype_digit($id)) {
            return $this->renderSite($user, $site, ['Choose a cron job to delete.'], 422);
        }

        $result = $this->privileged->run('cron:delete', ['--id=' . $id, '--force']);

        if (!$result->successful()) {
            return $this->renderSite($user, $site, [$this->failure('delete cron job', $id, $result)], 502);
        }

        $this->events?->record(
            'cron.delete',
            sprintf('Cron job #%s was deleted from the panel by "%s".', $id, $user->username),
            ['domain' => $site->domain, 'cron_id' => (int) $id],
            $user->id,
            $ipAddress,
            'warning',
        );

        $this->session->flash('info', sprintf('Cron job #%s deleted.', $id));

        return PanelResponse::redirect('/sites/' . $site->domain, 303);
    }

    /**
     * @param array<string, mixed> $post
     */
    private function installCertificate(User $user, SiteSummary $site, array $post, ?string $ipAddress): PanelResponse
    {
        $email = trim($this->string($post['email'] ?? null) ?? '');
        $arguments = ['--domain=' . $site->domain];

        if ($email !== '') {
            $arguments[] = '--email=' . $email;
        }

        $result = $this->privileged->run('site:ssl:install', $arguments);

        if (!$result->successful()) {
            return $this->renderSite($user, $site, [$this->failure('request a certificate for', $site->domain, $result)], 502);
        }

        $this->events?->record(
            'site.ssl.install',
            sprintf('A certificate was installed for %s from the panel by "%s".', $site->domain, $user->username),
            ['domain' => $site->domain],
            $user->id,
            $ipAddress,
        );

        $this->session->flash('info', sprintf('%s has a trusted certificate; HTTP/3 can be advertised.', $site->domain));

        return PanelResponse::redirect('/sites/' . $site->domain, 303);
    }

    /**
     * @param array<string, mixed> $post
     */
    private function update(User $user, SiteSummary $site, array $post, ?string $ipAddress): PanelResponse
    {
        if (!$site->isPhp()) {
            return $this->renderSite($user, $site, [
                'Only PHP sites have a PHP version and a document root to change; this site is managed by its type-specific settings.',
            ], 422);
        }

        $errors = [];
        $phpVersion = $site->phpVersion;
        $rootDirectory = $site->rootDirectory;

        try {
            $phpVersion = DomainValidator::assertPhpVersion($this->string($post['php'] ?? null) ?? $site->phpVersion ?? DomainValidator::DEFAULT_PHP);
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

    /**
     * @param array<string, mixed> $post
     */
    private function updateApplication(User $user, SiteSummary $site, array $post, ?string $ipAddress): PanelResponse
    {
        if ($site->isPhp()) {
            return $this->renderSite($user, $site, ['PHP sites use the PHP settings form above.'], 422);
        }

        $arguments = ['--domain=' . $site->domain];
        $changed = false;
        $rootDirectory = trim($this->string($post['root_directory'] ?? null) ?? '');

        if ($rootDirectory !== '' && $rootDirectory !== $site->rootDirectory) {
            $arguments[] = '--root-directory=' . $rootDirectory;
            $changed = true;
        }

        $http3 = ($post['http3'] ?? null) === '1';

        if ($http3 !== $site->http3) {
            $arguments[] = $http3 ? '--http3' : '--no-http3';
            $changed = true;
        }

        if ($site->isApplication()) {
            $appPort = trim($this->string($post['app_port'] ?? null) ?? '');

            if ($appPort !== '' && (int) $appPort !== $site->appPort) {
                $arguments[] = '--app-port=' . $appPort;
                $changed = true;
            }

            $appCommand = trim($this->string($post['app_command'] ?? null) ?? '');

            if ($appCommand !== '' && $appCommand !== $site->appCommand) {
                $arguments[] = '--app-command=' . $appCommand;
                $changed = true;
            }
        }

        if ($site->siteType === SiteType::REVERSE_PROXY) {
            $proxyUrl = trim($this->string($post['proxy_url'] ?? null) ?? '');

            if ($proxyUrl !== '' && $proxyUrl !== $site->reverseProxyUrl) {
                $arguments[] = '--proxy-url=' . $proxyUrl;
                $changed = true;
            }
        }

        if (!$changed) {
            $this->session->flash('info', sprintf('Nothing changed for %s.', $site->domain));

            return PanelResponse::redirect('/sites/' . $site->domain, 303);
        }

        $result = $this->privileged->run('site:update:app', $arguments);

        if (!$result->successful()) {
            return $this->renderSite($user, $site, [$this->failure('change', $site->domain, $result)], 502);
        }

        $this->events?->record(
            'site.update',
            sprintf('Site %s was changed from the panel by "%s".', $site->domain, $user->username),
            ['domain' => $site->domain, 'arguments' => implode(' ', $arguments)],
            $user->id,
            $ipAddress,
        );

        $this->session->flash('info', sprintf('%s updated.', $site->domain));

        return PanelResponse::redirect('/sites/' . $site->domain, 303);
    }

    private function vhostForm(User $user, string $domain): PanelResponse
    {
        $site = $this->findSite($domain);

        if ($site === null) {
            return $this->view->notFound('/sites/' . $domain);
        }

        if (!$user->isAdmin()) {
            return $this->view->forbidden('Only an administrator may edit a raw nginx vhost.');
        }

        $result = $this->privileged->run('site:vhost:show', ['--domain=' . $site->domain]);

        if (!$result->successful()) {
            return $this->renderVhost($user, $site, '', [$this->failure('read the vhost of', $site->domain, $result)], 502);
        }

        return $this->renderVhost($user, $site, $result->output, []);
    }

    /**
     * @param array<string, mixed> $post
     */
    private function saveVhost(User $user, string $domain, array $post, ?string $ipAddress): PanelResponse
    {
        $site = $this->findSite($domain);

        if ($site === null) {
            return $this->view->notFound('/sites/' . $domain);
        }

        if (!$user->isAdmin()) {
            return $this->view->forbidden('Only an administrator may edit a raw nginx vhost.');
        }

        if (!$this->csrfAccepts($post)) {
            return $this->renderVhost($user, $site, $this->string($post['vhost'] ?? null) ?? '', [Csrf::failureMessage()], 400);
        }

        $contents = $this->string($post['vhost'] ?? null) ?? '';

        if (trim($contents) === '') {
            return $this->renderVhost($user, $site, $contents, ['The vhost must not be empty.'], 422);
        }

        $result = $this->privileged->run('site:vhost:save', ['--domain=' . $site->domain], $contents);

        if (!$result->successful()) {
            return $this->renderVhost($user, $site, $contents, [$this->failure('save the vhost of', $site->domain, $result)], 502);
        }

        $this->events?->record(
            'site.vhost.save',
            sprintf('The vhost of %s was edited from the panel by "%s".', $site->domain, $user->username),
            ['domain' => $site->domain],
            $user->id,
            $ipAddress,
            'warning',
        );

        $this->session->flash('info', sprintf('Vhost of %s saved and nginx reloaded.', $site->domain));

        return PanelResponse::redirect('/sites/' . $site->domain, 303);
    }

    /**
     * @param list<string> $errors
     */
    private function renderVhost(User $user, SiteSummary $site, string $contents, array $errors, int $status = 200): PanelResponse
    {
        return $this->view->render('site-vhost.html.twig', $this->page($user, [
            'title' => 'Vhost of ' . $site->domain,
            'site' => $site->toContext(),
            'contents' => $contents,
            'errors' => $errors,
        ]), $status);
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

    private function newTypeForm(User $user, string $type): PanelResponse
    {
        if ($type === SiteType::PHP) {
            return $this->newPhpForm($user);
        }

        return $this->view->render('site-new-generic.html.twig', $this->page($user, [
            'title' => 'New ' . SiteType::label($type) . ' site',
            'type' => $type,
            'type_label' => SiteType::label($type),
            'php_versions' => DomainValidator::PHP_VERSIONS,
            'values' => [
                'domain' => '',
                'site_user' => '',
                'site_user_password' => SitePassword::suggest(),
                'php' => DomainValidator::DEFAULT_PHP,
                'root_directory' => DomainValidator::DEFAULT_ROOT_DIRECTORY,
                'http3' => true,
                'ssh_key' => '',
                'app_port' => '',
                'app_command' => $type === SiteType::NODEJS ? '/usr/bin/node index.js' : '/usr/bin/python3 app.py',
                'proxy_url' => '',
                'php_fpm_port' => '',
            ],
            'password_length' => DomainValidator::MIN_PASSWORD_LENGTH,
            'errors' => [],
        ]));
    }

    /**
     * @param array<string, mixed> $post
     */
    private function createTyped(User $user, string $type, array $post, ?string $ipAddress): PanelResponse
    {
        // Reuse the PHP form for WordPress: it has exactly the PHP fields and
        // the same pool semantics.
        if ($type === SiteType::WORDPRESS) {
            return $this->createWordpress($user, $post, $ipAddress);
        }

        $values = [
            'domain' => trim($this->string($post['domain'] ?? null) ?? ''),
            'site_user' => trim($this->string($post['site_user'] ?? null) ?? ''),
            'site_user_password' => $this->string($post['site_user_password'] ?? null) ?? '',
            'root_directory' => trim($this->string($post['root_directory'] ?? null) ?? ''),
            'http3' => ($post['http3'] ?? null) === '1',
            'ssh_key' => $this->string($post['ssh_key'] ?? null) ?? '',
            'app_port' => trim($this->string($post['app_port'] ?? null) ?? ''),
            'app_command' => trim($this->string($post['app_command'] ?? null) ?? ''),
            'proxy_url' => trim($this->string($post['proxy_url'] ?? null) ?? ''),
        ];

        if (!$this->csrfAccepts($post)) {
            return $this->renderTypedForm($user, $type, $values, [Csrf::failureMessage()], 400);
        }

        $errors = [];
        $domain = null;
        $siteUser = null;
        $rootDirectory = null;
        $password = null;

        try {
            $domain = DomainValidator::assertDomain($values['domain']);
        } catch (InvalidArgumentException $exception) {
            $errors[] = $exception->getMessage();
        }

        try {
            $siteUser = $values['site_user'] === ''
                ? DomainValidator::siteUserFromDomain($values['domain'])
                : DomainValidator::assertSiteUser($values['site_user']);
        } catch (InvalidArgumentException $exception) {
            $errors[] = $exception->getMessage();
        }

        try {
            $rootDirectory = DomainValidator::assertRootDirectory(
                $values['root_directory'] === '' ? DomainValidator::DEFAULT_ROOT_DIRECTORY : $values['root_directory'],
            );
        } catch (InvalidArgumentException $exception) {
            $errors[] = $exception->getMessage();
        }

        if ($values['site_user_password'] !== '') {
            try {
                $password = DomainValidator::assertSiteUserPassword($values['site_user_password'], $siteUser);
            } catch (InvalidArgumentException $exception) {
                $errors[] = $exception->getMessage();
            }
        }

        $keys = $this->publicKeys($values['ssh_key'], $errors);
        $arguments = [
            '--domain=' . ($domain ?? $values['domain']),
            '--site-user=' . ($siteUser ?? $values['site_user']),
            '--root-directory=' . ($rootDirectory ?? DomainValidator::DEFAULT_ROOT_DIRECTORY),
        ];

        if (!$values['http3']) {
            $arguments[] = '--no-http3';
        }

        if ($password !== null) {
            $arguments[] = '--site-user-password-stdin';
        }

        foreach ($keys as $key) {
            $arguments[] = '--ssh-key=' . $key;
        }

        $command = match ($type) {
            SiteType::STATIC => 'site:add:static',
            SiteType::REVERSE_PROXY => 'site:add:reverse-proxy',
            SiteType::NODEJS => 'site:add:nodejs',
            SiteType::PYTHON => 'site:add:python',
            default => null,
        };

        if ($command === null) {
            return $this->view->notFound('/sites/new/' . $type);
        }

        if ($type === SiteType::REVERSE_PROXY) {
            if ($values['proxy_url'] === '') {
                $errors[] = 'The upstream URL is required, for example http://127.0.0.1:3000.';
            } else {
                $arguments[] = '--proxy-url=' . $values['proxy_url'];
            }
        }

        if (SiteType::isApplication($type)) {
            if ($values['app_port'] !== '') {
                if (!ctype_digit($values['app_port'])) {
                    $errors[] = 'The application port must be a number.';
                } else {
                    $arguments[] = '--app-port=' . $values['app_port'];
                }
            }

            if ($values['app_command'] !== '') {
                $arguments[] = '--app-command=' . $values['app_command'];
            }
        }

        if ($domain !== null && $this->catalog->find($domain) !== null) {
            $errors[] = sprintf('%s is already managed by this panel; open it to change its settings.', $domain);
        }

        if ($errors !== [] || $domain === null || $siteUser === null || $rootDirectory === null) {
            return $this->renderTypedForm($user, $type, $values, $errors, 422);
        }

        $result = $this->privileged->run($command, $arguments, $password === null ? null : $password . "\n");

        if (!$result->successful()) {
            return $this->renderTypedForm($user, $type, $values, [$this->failure('create', $domain, $result)], 502);
        }

        $this->events?->record(
            'site.add',
            sprintf('Site %s (%s) was created from the panel by "%s".', $domain, $type, $user->username),
            ['domain' => $domain, 'site_user' => $siteUser, 'site_type' => $type],
            $user->id,
            $ipAddress,
        );

        $site = $this->catalog->find($domain);

        if ($site === null) {
            $this->session->flash('warning', sprintf('The site %s was created, but its row is missing from the panel database.', $domain));

            return PanelResponse::redirect('/sites', 303);
        }

        $this->assignToManager($user, $site);

        return $this->renderSite($user, $site, [], 201, [
            'credentials' => ['site_user' => $siteUser, 'password' => $password],
        ]);
    }

    /**
     * @param array<string, mixed> $post
     */
    private function createWordpress(User $user, array $post, ?string $ipAddress): PanelResponse
    {
        $values = $this->createValues($post);
        $typed = [
            'domain' => $values['domain'],
            'site_user' => $values['site_user'],
            'site_user_password' => $values['site_user_password'],
            'root_directory' => $values['root_directory'],
            'http3' => $values['http3'],
            'ssh_key' => $values['ssh_key'],
            'php' => $values['php'],
            'php_fpm_port' => trim($this->string($post['php_fpm_port'] ?? null) ?? ''),
        ];

        if (!$this->csrfAccepts($post)) {
            return $this->renderTypedForm($user, SiteType::WORDPRESS, $typed, [Csrf::failureMessage()], 400);
        }

        $errors = [];
        $domain = null;
        $siteUser = null;
        $phpVersion = null;
        $rootDirectory = null;
        $password = null;

        try {
            $domain = DomainValidator::assertDomain($values['domain']);
        } catch (InvalidArgumentException $exception) {
            $errors[] = $exception->getMessage();
        }

        try {
            $siteUser = $values['site_user'] === ''
                ? DomainValidator::siteUserFromDomain($values['domain'])
                : DomainValidator::assertSiteUser($values['site_user']);
        } catch (InvalidArgumentException $exception) {
            $errors[] = $exception->getMessage();
        }

        try {
            $phpVersion = DomainValidator::assertPhpVersion($values['php'] === '' ? DomainValidator::DEFAULT_PHP : $values['php']);
        } catch (InvalidArgumentException $exception) {
            $errors[] = $exception->getMessage();
        }

        try {
            $rootDirectory = DomainValidator::assertRootDirectory(
                $values['root_directory'] === '' ? DomainValidator::DEFAULT_ROOT_DIRECTORY : $values['root_directory'],
            );
        } catch (InvalidArgumentException $exception) {
            $errors[] = $exception->getMessage();
        }

        if ($values['site_user_password'] !== '') {
            try {
                $password = DomainValidator::assertSiteUserPassword($values['site_user_password'], $siteUser);
            } catch (InvalidArgumentException $exception) {
                $errors[] = $exception->getMessage();
            }
        }

        $keys = $this->publicKeys($values['ssh_key'], $errors);

        if ($domain !== null && $this->catalog->find($domain) !== null) {
            $errors[] = sprintf('%s is already managed by this panel; open it to change its settings.', $domain);
        }

        if ($errors !== [] || $domain === null || $siteUser === null || $phpVersion === null || $rootDirectory === null) {
            return $this->renderTypedForm($user, SiteType::WORDPRESS, $typed, $errors, 422);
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
            $arguments[] = '--site-user-password-stdin';
        }

        foreach ($keys as $key) {
            $arguments[] = '--ssh-key=' . $key;
        }

        $result = $this->privileged->run('site:add:wordpress', $arguments, $password === null ? null : $password . "\n");

        if (!$result->successful()) {
            return $this->renderTypedForm($user, SiteType::WORDPRESS, $typed, [$this->failure('create', $domain, $result)], 502);
        }

        $this->events?->record(
            'site.add',
            sprintf('WordPress site %s was created from the panel by "%s".', $domain, $user->username),
            ['domain' => $domain, 'site_user' => $siteUser, 'site_type' => SiteType::WORDPRESS],
            $user->id,
            $ipAddress,
        );

        $site = $this->catalog->find($domain);

        if ($site === null) {
            $this->session->flash('warning', sprintf('The site %s was created, but its row is missing from the panel database.', $domain));

            return PanelResponse::redirect('/sites', 303);
        }

        $this->assignToManager($user, $site);

        return $this->renderSite($user, $site, [], 201, [
            'credentials' => ['site_user' => $siteUser, 'password' => $password],
        ]);
    }

    /**
     * @param array<string, mixed> $values
     * @param list<string>         $errors
     */
    private function renderTypedForm(User $user, string $type, array $values, array $errors, int $status): PanelResponse
    {
        if ($type === SiteType::PHP) {
            return $this->newPhpForm($user, $values, $errors, $status);
        }

        return $this->view->render('site-new-generic.html.twig', $this->page($user, [
            'title' => 'New ' . SiteType::label($type) . ' site',
            'type' => $type,
            'type_label' => SiteType::label($type),
            'php_versions' => DomainValidator::PHP_VERSIONS,
            'values' => $values + [
                'domain' => '',
                'site_user' => '',
                'site_user_password' => SitePassword::suggest(),
                'php' => DomainValidator::DEFAULT_PHP,
                'root_directory' => DomainValidator::DEFAULT_ROOT_DIRECTORY,
                'http3' => true,
                'ssh_key' => '',
                'app_port' => '',
                'app_command' => '',
                'proxy_url' => '',
                'php_fpm_port' => '',
            ],
            'password_length' => DomainValidator::MIN_PASSWORD_LENGTH,
            'errors' => $errors,
        ]), $status);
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
            'databases' => $this->databasesFor($site),
            'cron_jobs' => $this->cronsFor($site),
        ]), $status);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function cronsFor(SiteSummary $site): array
    {
        try {
            $jobs = $this->crons?->all($site->domain) ?? [];
        } catch (\Throwable) {
            return [];
        }

        return array_map(
            static fn ($job): array => $job->toContext(),
            $jobs,
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function databasesFor(SiteSummary $site): array
    {
        try {
            $databases = $this->databases?->all($site->domain) ?? [];
        } catch (\Throwable) {
            return [];
        }

        return array_map(
            static fn ($database): array => $database->toContext(),
            $databases,
        );
    }

    private function isScoped(User $user): bool
    {
        return $user->role === 'site-manager';
    }

    private function assignToManager(User $user, SiteSummary $site): void
    {
        if (!$this->isScoped($user)) {
            return;
        }

        try {
            $this->catalog->assignUser($user->id, $site->domain);
        } catch (\Throwable $exception) {
            $this->events?->record(
                'site.assign.failed',
                sprintf('The new site %s could not be assigned to "%s".', $site->domain, $user->username),
                ['domain' => $site->domain, 'error' => $exception->getMessage()],
                $user->id,
                null,
                'warning',
            );
        }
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
