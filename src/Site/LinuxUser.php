<?php

declare(strict_types=1);

namespace OpenHosting\Site;

use OpenHosting\Support\DomainValidator;
use OpenHosting\System\CommandResult;
use OpenHosting\System\CommandRunner;
use OpenHosting\System\SymfonyCommandRunner;
use RuntimeException;

/**
 * One Linux account per site, the CloudPanel model: the account owns the site
 * files and is the user the site's PHP-FPM pool runs as.
 *
 * Reuse is allowed (CloudPanel lets one site user own several sites) but only
 * for a real site account: an ordinary uid, its own primary group and a home
 * exactly below `$homeBase`. Anything else - `root`, a service account, a home
 * somewhere else - is refused instead of quietly repaired, because "repairing"
 * an account is how a panel turns into a privilege escalation.
 */
final class LinuxUser
{
    public const MIN_UID = 1000;

    private const HOST_KEY_TYPES = 'ssh-ed25519|ssh-rsa|ecdsa-sha2-nistp256|ecdsa-sha2-nistp384|ecdsa-sha2-nistp521|sk-ssh-ed25519@openssh\.com|sk-ecdsa-sha2-nistp256@openssh\.com';

    public function __construct(
        private readonly CommandRunner $runner = new SymfonyCommandRunner(),
        private readonly string $homeBase = '/home',
        private readonly string $shell = '/bin/bash',
        private readonly string $useradd = '/usr/sbin/useradd',
        private readonly string $usermod = '/usr/sbin/usermod',
        private readonly string $userdel = '/usr/sbin/userdel',
        private readonly string $chpasswd = '/usr/sbin/chpasswd',
        private readonly string $chown = '/usr/bin/chown',
        private readonly string $getent = '/usr/bin/getent',
        private readonly string $id = '/usr/bin/id',
        private readonly string $setfacl = '/usr/bin/setfacl',
    ) {
    }

    public function homeDirectory(string $siteUser): string
    {
        return rtrim($this->homeBase, '/') . '/' . DomainValidator::assertSiteUser($siteUser);
    }

    /**
     * @return array{uid: int, gid: int, home: string, shell: string}|null
     */
    public function account(string $siteUser): ?array
    {
        $result = $this->runner->run([$this->getent, 'passwd', DomainValidator::assertSiteUser($siteUser)]);

        if (!$result->successful()) {
            return null;
        }

        $fields = explode(':', trim($result->output));

        if (count($fields) < 7) {
            return null;
        }

        return [
            'uid' => (int) $fields[2],
            'gid' => (int) $fields[3],
            'home' => $fields[5],
            'shell' => $fields[6],
        ];
    }

    public function exists(string $siteUser): bool
    {
        return $this->account($siteUser) !== null;
    }

    public function primaryGroup(string $siteUser): ?string
    {
        $result = $this->runner->run([$this->id, '-gn', DomainValidator::assertSiteUser($siteUser)]);

        if (!$result->successful()) {
            return null;
        }

        $group = trim($result->output);

        return $group === '' ? null : $group;
    }

    /**
     * Refuse to adopt an account that is not a site account. Called before a
     * site is attached to an existing user, never to "fix" that user.
     */
    public function assertUsable(string $siteUser): void
    {
        $siteUser = DomainValidator::assertSiteUser($siteUser);
        $account = $this->account($siteUser);

        if ($account === null) {
            return;
        }

        if ($account['uid'] < self::MIN_UID) {
            throw new RuntimeException(sprintf(
                'Refusing to use "%s" as a site user: uid %d belongs to a system account.',
                $siteUser,
                $account['uid'],
            ));
        }

        $expectedHome = $this->homeDirectory($siteUser);

        if (rtrim($account['home'], '/') !== $expectedHome) {
            throw new RuntimeException(sprintf(
                'Refusing to use "%s" as a site user: its home is "%s", not "%s".',
                $siteUser,
                $account['home'],
                $expectedHome,
            ));
        }

        $group = $this->primaryGroup($siteUser);

        if ($group !== $siteUser) {
            throw new RuntimeException(sprintf(
                'Refusing to use "%s" as a site user: its primary group is "%s", not "%s".',
                $siteUser,
                $group ?? 'unknown',
                $siteUser,
            ));
        }
    }

    /**
     * Create the account, or reuse an existing site account.
     *
     * @param list<string>          $sshKeys public keys or paths to files with keys
     * @param callable(string):void $log
     *
     * @return bool true when the account was created, false when it was reused
     */
    public function create(string $siteUser, ?string $password, array $sshKeys, callable $log): bool
    {
        $siteUser = DomainValidator::assertSiteUser($siteUser);

        if ($this->exists($siteUser)) {
            $this->assertUsable($siteUser);
            $log(sprintf(
                'Reusing the existing site user "%s"; every site of this user shares one uid and can read the others\' files.',
                $siteUser,
            ));

            return false;
        }

        $this->run(
            [
                $this->useradd,
                '--create-home',
                // Guarantees the primary group is named after the account, which
                // assertUsable() checks before a later site reuses this user.
                '--user-group',
                '--home-dir',
                $this->homeDirectory($siteUser),
                '--shell',
                $this->shell,
                '--comment',
                'OpenHosting site',
                $siteUser,
            ],
            sprintf('create the site user "%s"', $siteUser),
        );

        if ($password !== null) {
            // The password only ever travels on stdin: an argument would show
            // up in /proc/<pid>/cmdline and in the caller's shell history.
            $this->run(
                [$this->chpasswd],
                sprintf('set the password of "%s"', $siteUser),
                $siteUser . ':' . $password . "\n",
            );
        } else {
            $this->run([$this->usermod, '--lock', $siteUser], sprintf('lock the site user "%s"', $siteUser));
            $log(sprintf('The site user "%s" has no password; add an SSH key to enable SFTP/SSH.', $siteUser));
        }

        foreach ($sshKeys as $key) {
            $this->installSshKey($siteUser, $key);
        }

        return true;
    }

    /**
     * Delete the account, optionally with its home directory.
     *
     * The same gate as `create()` applies: an account this class would refuse to
     * adopt may not be deleted either, so a typo in a domain can never reach
     * `root`, a service account or a home that belongs to someone else.
     *
     * @param callable(string):void $log
     */
    public function remove(string $siteUser, bool $deleteHome, callable $log): void
    {
        $siteUser = DomainValidator::assertSiteUser($siteUser);

        if (!$this->exists($siteUser)) {
            $log(sprintf('The site user "%s" does not exist; nothing to delete.', $siteUser));

            return;
        }

        $this->assertUsable($siteUser);

        $command = [$this->userdel];

        if ($deleteHome) {
            // --remove deletes the home only when the account really owns it, so
            // an unexpected path is left alone instead of being wiped.
            $command[] = '--remove';
        }

        $command[] = $siteUser;

        $this->run(
            $command,
            $deleteHome
                ? sprintf('delete the site user "%s" with its home directory', $siteUser)
                : sprintf('delete the site user "%s"', $siteUser),
        );

        $log(sprintf(
            'Deleted the site user "%s"%s.',
            $siteUser,
            $deleteHome ? ' and its home directory' : '',
        ));
    }

    /**
     * Home skeleton for a site: `htdocs/<domain>/<root-directory>`, `logs`,
     * `tmp` and `backups`, owned by the site user, with a 0700 home so the uid
     * boundary is real and not just cosmetic.
     *
     * @return string document root handed to nginx
     */
    public function createSkeleton(string $siteUser, string $domain, string $rootDirectory): string
    {
        $siteUser = DomainValidator::assertSiteUser($siteUser);
        $domain = DomainValidator::assertDomain($domain);
        $rootDirectory = DomainValidator::assertRootDirectory($rootDirectory);

        $home = $this->homeDirectory($siteUser);
        $this->ensureDirectory($home, 0700);

        foreach (['htdocs', 'logs', 'tmp', 'backups'] as $directory) {
            $this->ensureDirectory($home . '/' . $directory, 0750);
        }

        $documentRoot = $home . '/htdocs/' . $domain . '/' . $rootDirectory;
        $this->ensureDirectory($documentRoot, 0750);

        $this->run([$this->chown, '-R', $siteUser . ':' . $siteUser, $home], sprintf('chown the home directory of "%s"', $siteUser));

        return $documentRoot;
    }

    /**
     * Give an existing site a document root that is not there yet.
     *
     * A changed `root_directory` points at a directory nobody created. Creating
     * it with a `chown -R` of the whole home would re-read every file of every
     * site the account owns, so only the new path (and its parents, when they are
     * missing too) is handed over.
     *
     * @return string document root handed to nginx
     */
    public function ensureDocumentRoot(string $siteUser, string $domain, string $rootDirectory): string
    {
        $siteUser = DomainValidator::assertSiteUser($siteUser);
        $documentRoot = $this->homeDirectory($siteUser)
            . '/htdocs/' . DomainValidator::assertDomain($domain)
            . '/' . DomainValidator::assertRootDirectory($rootDirectory);

        $shallowestMissing = $documentRoot;
        $candidate = $documentRoot;

        while (!is_dir($candidate)) {
            $shallowestMissing = $candidate;
            $parent = dirname($candidate);

            if ($parent === $candidate) {
                break;
            }

            $candidate = $parent;
        }

        if (is_dir($documentRoot)) {
            return $documentRoot;
        }

        if (!@mkdir($documentRoot, 0750, true) && !is_dir($documentRoot)) {
            throw new RuntimeException(sprintf('Unable to create the document root "%s".', $documentRoot));
        }

        chmod($documentRoot, 0750);
        $this->run(
            [$this->chown, '-R', $siteUser . ':' . $siteUser, $shallowestMissing],
            sprintf('chown "%s"', $shallowestMissing),
        );

        return $documentRoot;
    }

    /**
     * Let nginx read a static site without widening the 0700 home.
     *
     * A PHP/Node/Python vhost only needs a loopback socket or port, but nginx
     * opens static files itself. POSIX ACLs are used for exactly the three
     * parent directories (execute) and the document root (read + execute), so
     * other local users still cannot enter `/home/<site-user>` while the worker
     * account can serve the site.
     *
     * @param callable(string): void $log
     */
    public function grantWebServerRead(string $siteUser, string $documentRoot, string $webUser, callable $log): void
    {
        $siteUser = DomainValidator::assertSiteUser($siteUser);

        if (!function_exists('posix_getpwnam') || posix_getpwnam($webUser) === false) {
            $log(sprintf('No "%s" account exists, so no nginx ACL was added to the static document root.', $webUser));

            return;
        }

        $home = $this->homeDirectory($siteUser);
        $parents = [$home, $home . '/htdocs', dirname($documentRoot)];

        foreach ($parents as $path) {
            if (is_dir($path)) {
                $this->run(
                    [$this->setfacl, '-m', 'u:' . $webUser . ':x', $path],
                    sprintf('give "%s" execute access to "%s"', $webUser, $path),
                );
            }
        }

        $this->run(
            [$this->setfacl, '-R', '-m', 'u:' . $webUser . ':rX', $documentRoot],
            sprintf('give "%s" read access to "%s"', $webUser, $documentRoot),
        );
        $log(sprintf('nginx account "%s" can read %s (ACL; the home stays 0700).', $webUser, $documentRoot));
    }

    /**
     * The one place that decides what an acceptable SSH public key looks like,
     * shared by `installSshKey()` and the panel form.
     */
    public static function isValidPublicKey(string $line): bool
    {
        return preg_match('/^(' . self::HOST_KEY_TYPES . ')\s+[A-Za-z0-9+\/=]+(?:\s+.*)?$/', trim($line)) === 1;
    }

    /**
     * @return list<string> the lines currently in authorized_keys
     */
    public function authorizedKeys(string $siteUser): array
    {
        $path = $this->authorizedKeysPath($siteUser);

        if (!is_file($path)) {
            return [];
        }

        $contents = (string) file_get_contents($path);

        return array_values(array_filter(
            array_map('trim', preg_split('/\R/', $contents) ?: []),
            static fn (string $line): bool => $line !== '' && !str_starts_with($line, '#'),
        ));
    }

    /**
     * Remove one key from authorized_keys, by its exact line or by its SHA256
     * fingerprint. Returns the number of lines removed.
     */
    public function removeSshKey(string $siteUser, string $keyOrFingerprint): int
    {
        $siteUser = DomainValidator::assertSiteUser($siteUser);
        $needle = trim($keyOrFingerprint);

        if ($needle === '') {
            throw new RuntimeException('A key or fingerprint is required.');
        }

        $path = $this->authorizedKeysPath($siteUser);

        if (!is_file($path)) {
            return 0;
        }

        $kept = [];
        $removed = 0;

        foreach ($this->authorizedKeys($siteUser) as $line) {
            $matches = $line === $needle
                || (!str_starts_with($needle, 'SHA256:') && str_contains($line, $needle))
                || (str_starts_with($needle, 'SHA256:') && self::fingerprint($line) === $needle);

            if ($matches) {
                ++$removed;
                continue;
            }

            $kept[] = $line;
        }

        if ($removed === 0) {
            return 0;
        }

        $contents = $kept === [] ? '' : implode("\n", $kept) . "\n";
        $temporary = $path . '.tmp';

        if (@file_put_contents($temporary, $contents) === false) {
            throw new RuntimeException(sprintf('Unable to write "%s".', $temporary));
        }

        chmod($temporary, 0600);

        if (!@rename($temporary, $path)) {
            @unlink($temporary);

            throw new RuntimeException(sprintf('Unable to move "%s" into place.', $temporary));
        }

        $this->run([$this->chown, $siteUser . ':' . $siteUser, $path], sprintf('hand "%s" to the site user "%s"', $path, $siteUser));

        return $removed;
    }

    /**
     * OpenSSH SHA256 fingerprint of a public key line.
     */
    public static function fingerprint(string $line): string
    {
        $fields = preg_split('/\s+/', trim($line)) ?: [];

        if (count($fields) < 2) {
            return '';
        }

        $blob = base64_decode($fields[1], true);

        if ($blob === false) {
            return '';
        }

        return 'SHA256:' . rtrim(base64_encode(hash('sha256', $blob, true)), '=');
    }

    public function authorizedKeysPath(string $siteUser): string
    {
        return $this->homeDirectory($siteUser) . '/.ssh/authorized_keys';
    }

    /**
     * Small JSON files the restricted `ohsite` CLI can read without access to
     * the panel database. They contain no secrets.
     *
     * @param array<string, string|int|bool|null> $metadata
     */
    public function writeSiteMetadata(string $siteUser, string $domain, array $metadata): void
    {
        $siteUser = DomainValidator::assertSiteUser($siteUser);
        $domain = DomainValidator::assertDomain($domain);
        $directory = $this->homeDirectory($siteUser) . '/.openhosting/sites';
        $this->ensureDirectory($directory, 0700);
        $path = $directory . '/' . $domain . '.json';
        $temporary = $path . '.tmp';

        if (@file_put_contents($temporary, json_encode($metadata, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)) === false) {
            throw new RuntimeException(sprintf('Unable to write "%s".', $temporary));
        }

        chmod($temporary, 0600);

        if (!@rename($temporary, $path)) {
            @unlink($temporary);

            throw new RuntimeException(sprintf('Unable to move "%s" into place.', $temporary));
        }

        $this->run(
            [$this->chown, '-R', $siteUser . ':' . $siteUser, $this->homeDirectory($siteUser) . '/.openhosting'],
            sprintf('hand the site metadata to "%s"', $siteUser),
        );
    }

    public function removeSiteMetadata(string $siteUser, string $domain): void
    {
        $siteUser = DomainValidator::assertSiteUser($siteUser);
        $domain = DomainValidator::assertDomain($domain);
        @unlink($this->homeDirectory($siteUser) . '/.openhosting/sites/' . $domain . '.json');
    }

    public function writeDatabaseCredentials(string $siteUser, string $database, string $username, string $password): void
    {
        $siteUser = DomainValidator::assertSiteUser($siteUser);
        $database = DomainValidator::assertDatabaseName($database);
        $username = DomainValidator::assertDatabaseName($username);
        $directory = $this->homeDirectory($siteUser) . '/.openhosting/databases';
        $this->ensureDirectory($directory, 0700);
        $path = $directory . '/' . $database . '.cnf';
        $temporary = $path . '.tmp';
        $contents = sprintf("[client]\nuser=%s\npassword=%s\nhost=127.0.0.1\ndatabase=%s\n", $username, $password, $database);

        if (@file_put_contents($temporary, $contents) === false) {
            throw new RuntimeException(sprintf('Unable to write "%s".', $temporary));
        }

        chmod($temporary, 0600);

        if (!@rename($temporary, $path)) {
            @unlink($temporary);

            throw new RuntimeException(sprintf('Unable to move "%s" into place.', $temporary));
        }

        $this->run(
            [$this->chown, '-R', $siteUser . ':' . $siteUser, $this->homeDirectory($siteUser) . '/.openhosting'],
            sprintf('hand the database credentials to "%s"', $siteUser),
        );
    }

    public function removeDatabaseCredentials(string $siteUser, string $database): void
    {
        $siteUser = DomainValidator::assertSiteUser($siteUser);
        $database = DomainValidator::assertDatabaseName($database);
        @unlink($this->homeDirectory($siteUser) . '/.openhosting/databases/' . $database . '.cnf');
    }

    public function installSshKey(string $siteUser, string $key): void
    {
        $siteUser = DomainValidator::assertSiteUser($siteUser);

        foreach ($this->readKeys($key) as $line) {
            if (!self::isValidPublicKey($line)) {
                throw new RuntimeException('Refusing to install an SSH key that is not a valid OpenSSH public key.');
            }

            $path = $this->homeDirectory($siteUser) . '/.ssh/authorized_keys';
            $directory = dirname($path);
            $this->ensureDirectory($directory, 0700);

            $existing = is_file($path) ? (string) file_get_contents($path) : '';

            if (!str_contains($existing, $line)) {
                $separator = $existing === '' || str_ends_with($existing, "\n") ? '' : "\n";
                file_put_contents($path, $existing . $separator . $line . "\n");
            }

            chmod($path, 0600);
            $this->run([$this->chown, $siteUser . ':' . $siteUser, $directory, $path], sprintf('hand "%s" to the site user "%s"', $path, $siteUser));
        }
    }

    /**
     * @return list<string>
     */
    private function readKeys(string $key): array
    {
        $candidate = trim($key);

        if ($candidate !== '' && is_file($candidate)) {
            $contents = (string) file_get_contents($candidate);
            $lines = preg_split('/\R/', $contents) ?: [];

            return array_values(array_filter(
                array_map('trim', $lines),
                static fn (string $line): bool => $line !== '' && !str_starts_with($line, '#'),
            ));
        }

        return $candidate === '' ? [] : [$candidate];
    }

    /**
     * @param list<string> $command
     */
    private function run(array $command, string $action, ?string $input = null): CommandResult
    {
        $result = $this->runner->run($command, $input);

        if (!$result->successful()) {
            throw new RuntimeException(sprintf('Unable to %s (%s).', $action, $result->describe()));
        }

        return $result;
    }

    private function ensureDirectory(string $path, int $mode): void
    {
        if (!is_dir($path) && !@mkdir($path, $mode, true) && !is_dir($path)) {
            throw new RuntimeException(sprintf('Unable to create directory "%s".', $path));
        }

        chmod($path, $mode);
    }
}
