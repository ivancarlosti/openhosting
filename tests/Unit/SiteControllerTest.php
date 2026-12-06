<?php

declare(strict_types=1);

namespace OpenHosting\Tests\Unit;

use DateTimeImmutable;
use DateTimeZone;
use OpenHosting\Auth\AuthService;
use OpenHosting\Auth\Csrf;
use OpenHosting\Auth\PasswordHasher;
use OpenHosting\Auth\Session;
use OpenHosting\Panel\PanelStatus;
use OpenHosting\Panel\SiteController;
use OpenHosting\Panel\View;
use OpenHosting\Site\SiteSummary;
use OpenHosting\Support\DomainValidator;
use OpenHosting\System\CommandResult;
use OpenHosting\System\PrivilegedRunner;
use OpenHosting\Tests\Support\ArraySessionStorage;
use OpenHosting\Tests\Support\InMemorySiteCatalog;
use OpenHosting\Tests\Support\InMemoryUserStore;
use OpenHosting\Tests\Support\RecordingPrivilegedRunner;
use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

/**
 * The site pages, end to end through Twig: every assertion here renders a real
 * template, so a missing context key fails as loudly as a wrong redirect.
 *
 * The privileged runner is a fake, which is the point: these tests prove what
 * argv and stdin a form produces. Nothing in this file needs sudo, nginx,
 * php-fpm or a database.
 */
final class SiteControllerTest extends TestCase
{
    private const PASSWORD = 'Sunflower-Delta-42';

    private const KEY = 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIExampleKeyMaterial operator@laptop';

    private Environment $twig;

    private ArraySessionStorage $storage;

    private Session $session;

    private InMemoryUserStore $users;

    private AuthService $auth;

    private InMemorySiteCatalog $catalog;

    private RecordingPrivilegedRunner $privileged;

    private DateTimeImmutable $now;

    protected function setUp(): void
    {
        $this->twig = new Environment(
            new FilesystemLoader(dirname(__DIR__, 2) . '/resources/views'),
            ['autoescape' => 'html', 'strict_variables' => true, 'debug' => false, 'cache' => false],
        );
        $this->now = new DateTimeImmutable('2026-05-15 10:00:00', new DateTimeZone('UTC'));
        $this->storage = new ArraySessionStorage();
        $this->session = new Session($this->storage, fn (): DateTimeImmutable => $this->now);
        $this->users = new InMemoryUserStore();
        $this->auth = new AuthService($this->users, new PasswordHasher(), fn (): DateTimeImmutable => $this->now);
        $this->catalog = new InMemorySiteCatalog();
        $this->privileged = new RecordingPrivilegedRunner();
    }

    public function testPathsOutsideSitesAreNotHandled(): void
    {
        $this->signIn();

        self::assertNull($this->controller()->handle('GET', '/'));
        self::assertNull($this->controller()->handle('GET', '/sitesx'));
        self::assertNull($this->controller()->handle('GET', '/sites/example.com/nonsense'));
        self::assertNull($this->controller()->handle('GET', '/sites/new/node'));
    }

    public function testASignedOutVisitorIsSentToTheSetupWizardOnAnEmptyPanel(): void
    {
        $response = $this->controller()->handle('GET', '/sites');

        self::assertSame(302, $response->status);
        self::assertSame('/setup', $response->headers['Location']);
    }

    public function testASignedOutVisitorIsSentToLoginOnceAnAccountExists(): void
    {
        $this->signIn();
        $this->session->logout();

        $response = $this->controller()->handle('GET', '/sites');

        self::assertSame(302, $response->status);
        self::assertSame('/login', $response->headers['Location']);
    }

    public function testWithoutADatabaseTheSitePagesExplainInsteadOfCrashing(): void
    {
        $this->signIn();

        // No AuthService at all: the panel could not read the `users` table.
        $controller = new SiteController($this->view(), $this->catalog, $this->privileged, null, $this->session);
        $response = $controller->handle('GET', '/sites');

        self::assertSame(503, $response->status);
        self::assertStringContainsString('cannot reach its MariaDB database', $response->body);
    }

    public function testTheUserRoleMayNotManageSites(): void
    {
        $this->signIn('user');

        $response = $this->controller()->handle('GET', '/sites');

        self::assertSame(403, $response->status);
        self::assertStringContainsString('site-manager', $response->body);
    }

    public function testTheSiteManagerRoleMayManageSites(): void
    {
        $this->signIn('site-manager');

        self::assertSame(200, $this->controller()->handle('GET', '/sites')->status);
    }



    public function testASiteManagerOnlySeesAssignedSites(): void
    {
        $this->signIn('site-manager');
        $user = $this->users->findByLogin('operator');
        $this->catalog->create('assigned.example.com', 'assigned-user');
        $this->catalog->create('other.example.com', 'other-user');
        self::assertNotNull($user);
        $this->catalog->assignUser($user->id, 'assigned.example.com');

        $response = $this->controller()->handle('GET', '/sites');

        self::assertSame(200, $response->status);
        self::assertStringContainsString('assigned.example.com', $response->body);
        self::assertStringNotContainsString('other.example.com', $response->body);
    }

    public function testASiteManagerCannotOpenAnUnassignedSite(): void
    {
        $this->signIn('site-manager');
        $this->catalog->create('other.example.com', 'other-user');

        $response = $this->controller()->handle('GET', '/sites/other.example.com');

        self::assertSame(403, $response->status);
        self::assertStringContainsString('not assigned', $response->body);
    }

    public function testASiteManagerCreatingASiteGetsItAssigned(): void
    {
        $this->signIn('site-manager');
        $this->fakeOhctl();
        $user = $this->users->findByLogin('operator');
        self::assertNotNull($user);

        $response = $this->controller()->handle('POST', '/sites/new/php', $this->form([
            'domain' => 'new.example.com',
        ]));

        self::assertSame(201, $response->status);
        self::assertTrue($this->catalog->canManage($user->id, 'new.example.com'));
    }

    public function testTheListRendersEverySite(): void
    {
        $this->signIn();
        $this->catalog->create('b.example.com', 'b-user', status: SiteSummary::STATUS_SUSPENDED);
        $this->catalog->create('a.example.com', 'a-user');

        $response = $this->controller()->handle('GET', '/sites');

        self::assertSame(200, $response->status);
        self::assertStringContainsString('a.example.com', $response->body);
        self::assertStringContainsString('/home/b-user/htdocs/b.example.com/public', $response->body);
        self::assertStringContainsString('state-suspended', $response->body);
        // Ordered by domain, so the panel shows the same list the CLI prints.
        self::assertLessThan(
            (int) strpos($response->body, 'b.example.com'),
            (int) strpos($response->body, 'a.example.com'),
        );
    }

    public function testAnEmptyListSaysThereAreNoSites(): void
    {
        $this->signIn();

        $response = $this->controller()->handle('GET', '/sites');

        self::assertSame(200, $response->status);
        self::assertStringContainsString('No sites yet', $response->body);
    }

    public function testPostingToTheListIsRejectedWith405(): void
    {
        $this->signIn();

        $response = $this->controller()->handle('POST', '/sites', $this->form());

        self::assertSame(405, $response->status);
        self::assertSame('GET, HEAD', $response->headers['Allow']);
        self::assertSame([], $this->privileged->runs);
    }

    public function testTheNewSitePageOffersThePhpWizard(): void
    {
        $this->signIn();

        $response = $this->controller()->handle('GET', '/sites/new');

        self::assertSame(200, $response->status);
        self::assertStringContainsString('/sites/new/php', $response->body);
    }

    public function testThePhpFormSuggestsAPasswordAndListsTheVersions(): void
    {
        $this->signIn();

        $response = $this->controller()->handle('GET', '/sites/new/php');

        self::assertSame(200, $response->status);

        $suggested = $this->suggestedPassword($response->body);

        self::assertGreaterThanOrEqual(DomainValidator::MIN_PASSWORD_LENGTH, strlen($suggested));
        self::assertNotSame('', DomainValidator::assertSiteUserPassword($suggested));

        foreach (DomainValidator::PHP_VERSIONS as $version) {
            self::assertStringContainsString(sprintf('value="%s"', $version), $response->body);
        }
    }

    public function testCreatingASiteRunsTheCliAndShowsThePasswordOnce(): void
    {
        $this->signIn();
        $this->fakeOhctl();

        $response = $this->controller()->handle('POST', '/sites/new/php', $this->form([
            'domain' => 'Example.com',
            'site_user' => '',
            'site_user_password' => self::PASSWORD,
            'php' => '8.4',
            'root_directory' => 'web',
            'http3' => '1',
            'ssh_key' => "# a comment\n\n" . self::KEY,
        ]));

        self::assertSame(201, $response->status);
        self::assertStringContainsString(self::PASSWORD, $response->body);
        self::assertSame(['site:add:php'], $this->privileged->commands());

        $last = $this->privileged->last();
        self::assertNotNull($last);
        self::assertSame([
            '--domain=example.com',
            '--site-user=example-com',
            '--php=8.4',
            '--root-directory=web',
            '--site-user-password-stdin',
            '--ssh-key=' . self::KEY,
        ], $last['arguments']);
        // The password travels on stdin, never on argv: `ps` would show it to
        // every local user, including the site user it belongs to.
        self::assertSame(self::PASSWORD . "\n", $last['input']);
        self::assertStringNotContainsString(self::PASSWORD, implode(' ', $last['arguments']));
        // The generated password never reaches the page twice: no flash, no list.
        self::assertSame(1, substr_count($response->body, self::PASSWORD));
    }

    public function testCreatingWithoutHttp3PassesTheFlag(): void
    {
        $this->signIn();
        $this->fakeOhctl();

        $this->controller()->handle('POST', '/sites/new/php', $this->form([
            'domain' => 'example.com',
            'site_user_password' => '',
            'http3' => null,
        ]));

        self::assertStringContainsString('--no-http3', $this->privileged->lastArguments());
        // No password field: the account is created locked, so there is nothing
        // to pass on stdin and nothing to echo back.
        self::assertStringNotContainsString('--site-user-password-stdin', $this->privileged->lastArguments());
        self::assertNull($this->privileged->last()['input']);
    }

    public function testCreatingWithAnInvalidDomainRunsNothing(): void
    {
        $this->signIn();

        $response = $this->controller()->handle('POST', '/sites/new/php', $this->form([
            'domain' => 'not a domain',
            'site_user_password' => self::PASSWORD,
        ]));

        self::assertSame(422, $response->status);
        self::assertStringContainsString('Invalid domain name', $response->body);
        self::assertSame([], $this->privileged->runs);
    }

    public function testCreatingWithAnInvalidSiteUserRunsNothing(): void
    {
        $this->signIn();

        $response = $this->controller()->handle('POST', '/sites/new/php', $this->form([
            'domain' => 'example.com',
            'site_user' => 'root',
            'site_user_password' => self::PASSWORD,
        ]));

        self::assertSame(422, $response->status);
        self::assertStringContainsString('Invalid site user', $response->body);
        self::assertSame([], $this->privileged->runs);
    }

    public function testCreatingWithAWeakPasswordRunsNothing(): void
    {
        $this->signIn();

        $response = $this->controller()->handle('POST', '/sites/new/php', $this->form([
            'domain' => 'example.com',
            'site_user_password' => 'short',
        ]));

        self::assertSame(422, $response->status);
        self::assertStringContainsString('at least 12 characters', $response->body);
        self::assertSame([], $this->privileged->runs);
    }

    public function testCreatingWithAnInvalidSshKeyRunsNothing(): void
    {
        $this->signIn();

        $response = $this->controller()->handle('POST', '/sites/new/php', $this->form([
            'domain' => 'example.com',
            'site_user_password' => self::PASSWORD,
            'ssh_key' => 'ssh-rsa not-a-real-key',
        ]));

        self::assertSame(422, $response->status);
        self::assertStringContainsString('is not a valid OpenSSH public key', $response->body);
        self::assertSame([], $this->privileged->runs);
    }

    public function testCreatingADomainThePanelAlreadyManagesIsRejected(): void
    {
        $this->signIn();
        $this->catalog->create('example.com', 'example');

        $response = $this->controller()->handle('POST', '/sites/new/php', $this->form([
            'domain' => 'example.com',
            'site_user_password' => self::PASSWORD,
        ]));

        self::assertSame(422, $response->status);
        self::assertStringContainsString('is already managed by this panel', $response->body);
        self::assertSame([], $this->privileged->runs);
    }

    public function testCreatingWithoutTheCsrfTokenIsRefused(): void
    {
        $this->signIn();

        $response = $this->controller()->handle('POST', '/sites/new/php', [
            'domain' => 'example.com',
            'site_user_password' => self::PASSWORD,
        ]);

        self::assertSame(400, $response->status);
        self::assertStringContainsString(Csrf::failureMessage(), $response->body);
        self::assertSame([], $this->privileged->runs);
    }

    public function testAFailedCreateShowsWhatTheCommandPrinted(): void
    {
        $this->signIn();
        $this->privileged = new RecordingPrivilegedRunner(
            static fn (): CommandResult => new CommandResult(1, '', 'nginx: configuration file test failed'),
        );

        $response = $this->controller()->handle('POST', '/sites/new/php', $this->form([
            'domain' => 'example.com',
            'site_user_password' => self::PASSWORD,
        ]));

        self::assertSame(502, $response->status);
        self::assertStringContainsString('nginx: configuration file test failed', $response->body);
    }

    public function testATimedOutCreateSaysItMayBeHalfDone(): void
    {
        $this->signIn();
        $this->privileged = new RecordingPrivilegedRunner(
            static fn (): CommandResult => new CommandResult(124),
        );

        $response = $this->controller()->handle('POST', '/sites/new/php', $this->form([
            'domain' => 'example.com',
            'site_user_password' => self::PASSWORD,
        ]));

        self::assertSame(502, $response->status);
        self::assertStringContainsString('may be half done', $response->body);
    }

    public function testARefusedSudoIsExplainedInsteadOfBlamedOnTheSite(): void
    {
        $this->signIn();
        $this->privileged = new RecordingPrivilegedRunner(
            static fn (): CommandResult => new CommandResult(1, '', 'sudo: a password is required'),
        );

        $response = $this->controller()->handle('POST', '/sites/new/php', $this->form([
            'domain' => 'example.com',
            'site_user_password' => self::PASSWORD,
        ]));

        self::assertSame(502, $response->status);
        self::assertStringContainsString('/etc/sudoers.d/openhosting', $response->body);
    }

    public function testTheDetailPageShowsTheSite(): void
    {
        $this->signIn();
        $this->catalog->create('example.com', 'example');

        $response = $this->controller()->handle('GET', '/sites/example.com');

        self::assertSame(200, $response->status);
        self::assertStringContainsString('https://example.com', $response->body);
        self::assertStringContainsString('/home/example/htdocs/example.com/public', $response->body);
        self::assertStringContainsString('127.0.0.1:9001', $response->body);
        self::assertStringContainsString('Delete this site', $response->body);
    }

    public function testADomainThePanelDoesNotManageAnswers404(): void
    {
        $this->signIn();

        self::assertSame(404, $this->controller()->handle('GET', '/sites/example.com')->status);
        // A path segment that cannot be a domain is a typo, not a 422.
        self::assertSame(404, $this->controller()->handle('GET', '/sites/not%20a%20domain')->status);
    }

    public function testUpdatingThePhpVersionRunsTheCliAndRedirects(): void
    {
        $this->signIn();
        $this->catalog->create('example.com', 'example', '8.3');
        $this->privileged = new RecordingPrivilegedRunner(function (string $command): CommandResult {
            if ($command === 'site:update:php') {
                $this->catalog->create('example.com', 'example', '8.4');
            }

            return new CommandResult(0);
        });

        $response = $this->controller()->handle('POST', '/sites/example.com/update', $this->form([
            'php' => '8.4',
            'root_directory' => 'public',
            'http3' => '1',
        ]));

        self::assertSame(303, $response->status);
        self::assertSame('/sites/example.com', $response->headers['Location']);
        self::assertSame(
            '--domain=example.com --php=8.4 --root-directory=public --http3',
            $this->privileged->lastArguments(),
        );

        $page = $this->controller()->handle('GET', '/sites/example.com');
        self::assertStringContainsString('now runs PHP 8.4', $page->body);
    }

    public function testAnUnchangedUpdateRunsNothing(): void
    {
        $this->signIn();
        $this->catalog->create('example.com', 'example', '8.3');

        $response = $this->controller()->handle('POST', '/sites/example.com/update', $this->form([
            'php' => '8.3',
            'root_directory' => 'public',
            'http3' => '1',
        ]));

        self::assertSame(303, $response->status);
        self::assertSame([], $this->privileged->runs);
        $page = $this->controller()->handle('GET', '/sites/example.com');
        self::assertStringContainsString('Nothing changed', $page->body);
    }

    public function testTurningHttp3OffIsPassedAsTheNegativeFlag(): void
    {
        $this->signIn();
        $this->catalog->create('example.com', 'example', '8.3');

        $this->controller()->handle('POST', '/sites/example.com/update', $this->form([
            'php' => '8.3',
            'root_directory' => 'public',
            'http3' => null,
        ]));

        self::assertSame(
            '--domain=example.com --php=8.3 --root-directory=public --no-http3',
            $this->privileged->lastArguments(),
        );
    }

    public function testSuspendingRunsTheCliAndRedirects(): void
    {
        $this->signIn();
        $this->catalog->create('example.com', 'example');
        $this->privileged = new RecordingPrivilegedRunner(function (string $command): CommandResult {
            if ($command === 'site:suspend') {
                $this->catalog->create('example.com', 'example', status: SiteSummary::STATUS_SUSPENDED);
            }

            return new CommandResult(0);
        });

        $response = $this->controller()->handle('POST', '/sites/example.com/suspend', $this->form());

        self::assertSame(303, $response->status);
        self::assertSame(['site:suspend'], $this->privileged->commands());
        self::assertSame('--domain=example.com', $this->privileged->lastArguments());

        $page = $this->controller()->handle('GET', '/sites/example.com');
        self::assertStringContainsString('is now suspended', $page->body);
        self::assertStringContainsString('Serve this site again', $page->body);
    }

    public function testResumingRunsTheCliAndRedirects(): void
    {
        $this->signIn();
        $this->catalog->create('example.com', 'example', status: SiteSummary::STATUS_SUSPENDED);
        $this->privileged = new RecordingPrivilegedRunner(function (string $command): CommandResult {
            if ($command === 'site:resume') {
                $this->catalog->create('example.com', 'example');
            }

            return new CommandResult(0);
        });

        $response = $this->controller()->handle('POST', '/sites/example.com/resume', $this->form());

        self::assertSame(303, $response->status);
        self::assertSame(['site:resume'], $this->privileged->commands());
        $page = $this->controller()->handle('GET', '/sites/example.com');
        self::assertStringContainsString('is now active again', $page->body);
    }

    public function testASuspendFailureLeavesTheOperatorWithTheError(): void
    {
        $this->signIn();
        $this->catalog->create('example.com', 'example');
        $this->privileged = new RecordingPrivilegedRunner(
            static fn (): CommandResult => new CommandResult(1, '', 'nginx: [emerg] still could not bind()'),
        );

        $response = $this->controller()->handle('POST', '/sites/example.com/suspend', $this->form());

        self::assertSame(502, $response->status);
        self::assertStringContainsString('still could not bind()', $response->body);
        self::assertStringContainsString('Suspend this site', $response->body);
    }

    public function testTheActionPagesRejectGet(): void
    {
        $this->signIn();
        $this->catalog->create('example.com', 'example');

        foreach (['suspend', 'resume', 'delete', 'update'] as $action) {
            $response = $this->controller()->handle('GET', '/sites/example.com/' . $action);

            self::assertSame(405, $response->status, $action);
            self::assertSame('POST', $response->headers['Allow'], $action);
        }

        self::assertSame([], $this->privileged->runs);
    }

    public function testDeletingWithoutTypingTheDomainRunsNothing(): void
    {
        $this->signIn();
        $this->catalog->create('example.com', 'example');

        $response = $this->controller()->handle('POST', '/sites/example.com/delete', $this->form());

        self::assertSame(422, $response->status);
        self::assertStringContainsString('in the confirmation field', $response->body);
        self::assertSame([], $this->privileged->runs);
        self::assertNotNull($this->catalog->find('example.com'));
    }

    public function testDeletingASiteKeepsTheSiteUserByDefault(): void
    {
        $this->signIn();
        $this->catalog->create('example.com', 'example');
        $this->fakeOhctl();

        $response = $this->controller()->handle('POST', '/sites/example.com/delete', $this->form([
            'confirm_domain' => 'example.com',
        ]));

        self::assertSame(303, $response->status);
        self::assertSame('/sites', $response->headers['Location']);
        self::assertSame('--domain=example.com --force', $this->privileged->lastArguments());
        self::assertNull($this->catalog->find('example.com'));

        $page = $this->controller()->handle('GET', '/sites');
        self::assertStringContainsString('was deleted; the site user', $page->body);
    }

    public function testDeletingTheSiteUserIsPassedWhenItOwnsOnlyThisSite(): void
    {
        $this->signIn();
        $this->catalog->create('example.com', 'example');
        $this->fakeOhctl();

        $this->controller()->handle('POST', '/sites/example.com/delete', $this->form([
            'confirm_domain' => 'example.com',
            'delete_site_user' => '1',
        ]));

        self::assertStringContainsString('--delete-site-user', $this->privileged->lastArguments());

        $page = $this->controller()->handle('GET', '/sites');
        self::assertStringContainsString('and the site user', $page->body);
    }

    public function testDeletingASharedSiteUserIsRefusedWithAnExplanation(): void
    {
        $this->signIn();
        $this->catalog->create('example.com', 'example');
        $this->catalog->create('shop.example', 'example');

        $response = $this->controller()->handle('POST', '/sites/example.com/delete', $this->form([
            'confirm_domain' => 'example.com',
            'delete_site_user' => '1',
        ]));

        self::assertSame(422, $response->status);
        self::assertStringContainsString('also owns 1 other site(s)', $response->body);
        self::assertSame([], $this->privileged->runs);
        self::assertNotNull($this->catalog->find('example.com'));
    }

    public function testTheCsrfTokenIsRequiredForEveryMutation(): void
    {
        $this->signIn();
        $this->catalog->create('example.com', 'example');

        foreach (['update', 'suspend', 'resume', 'delete'] as $action) {
            $response = $this->controller()->handle(
                'POST',
                '/sites/example.com/' . $action,
                ['confirm_domain' => 'example.com', 'delete_site_user' => '1'],
            );

            self::assertSame(400, $response->status, $action);
            self::assertStringContainsString(Csrf::failureMessage(), $response->body, $action);
        }

        self::assertSame([], $this->privileged->runs);
    }
    public function testTheNewSitePageLinksEverySupportedType(): void
    {
        $this->signIn();

        $response = $this->controller()->handle('GET', '/sites/new');

        self::assertSame(200, $response->status);

        foreach (['php', 'wordpress', 'static', 'nodejs', 'python', 'reverse-proxy'] as $type) {
            self::assertStringContainsString('/sites/new/' . $type, $response->body);
        }
    }

    public function testTheStaticFormRendersWithoutApplicationFields(): void
    {
        $this->signIn();

        $response = $this->controller()->handle('GET', '/sites/new/static');

        self::assertSame(200, $response->status);
        self::assertStringContainsString('action="/sites/new/static"', $response->body);
        self::assertStringNotContainsString('Application port', $response->body);
        self::assertStringContainsString('name="_token"', $response->body);
    }

    public function testCreatingAStaticSiteRunsTheStaticCommand(): void
    {
        $this->signIn();

        $response = $this->controller()->handle('POST', '/sites/new/static', $this->form([
            'domain' => 'static.example.com',
        ]));

        self::assertSame(303, $response->status);
        self::assertSame('site:add:static', $this->privileged->last()['command']);
        self::assertStringContainsString('--domain=static.example.com', $this->privileged->lastArguments());
        self::assertStringContainsString('--site-user-password-stdin', $this->privileged->lastArguments());
        self::assertSame(self::PASSWORD . "\n", $this->privileged->last()['input']);
    }

    public function testCreatingADatabaseFromTheSitePageRunsDbAddAndShowsThePasswordOnce(): void
    {
        $this->signIn();
        $this->catalog->create('example.com', 'example-com');

        $response = $this->controller()->handle('POST', '/sites/example.com/databases', $this->form([
            'db_name' => 'example_db',
            'db_user' => 'example_user',
        ]));

        self::assertSame(201, $response->status);
        self::assertSame('db:add', $this->privileged->last()['command']);
        self::assertStringContainsString('--domain=example.com', $this->privileged->lastArguments());
        self::assertStringContainsString('--name=example_db', $this->privileged->lastArguments());
        self::assertStringContainsString('--user=example_user', $this->privileged->lastArguments());
        self::assertStringContainsString('--password-stdin', $this->privileged->lastArguments());
        self::assertNotSame('', (string) $this->privileged->last()['input']);
        self::assertStringContainsString('Database credentials', $response->body);
    }

    public function testDroppingADatabaseFromTheSitePageRunsDbDelete(): void
    {
        $this->signIn();
        $this->catalog->create('example.com', 'example-com');

        $response = $this->controller()->handle('POST', '/sites/example.com/databases-delete', $this->form([
            'database' => 'example_db',
        ]));

        self::assertSame(303, $response->status);
        self::assertSame('db:delete', $this->privileged->last()['command']);
        self::assertStringContainsString('--name=example_db', $this->privileged->lastArguments());
        self::assertStringContainsString('--force', $this->privileged->lastArguments());
    }

    public function testAddingACronJobFromTheSitePageRunsCronAdd(): void
    {
        $this->signIn();
        $this->catalog->create('example.com', 'example-com');

        $response = $this->controller()->handle('POST', '/sites/example.com/crons', $this->form([
            'schedule' => '0 4 * * *',
            'command' => '/usr/bin/php cron.php',
            'description' => 'nightly',
        ]));

        self::assertSame(303, $response->status);
        self::assertSame('cron:add', $this->privileged->last()['command']);
        self::assertStringContainsString('--domain=example.com', $this->privileged->lastArguments());
        self::assertStringContainsString('--schedule=0 4 * * *', $this->privileged->lastArguments());
        self::assertStringContainsString('--command=/usr/bin/php cron.php', $this->privileged->lastArguments());
    }

    public function testDeletingACronJobFromTheSitePageRunsCronDelete(): void
    {
        $this->signIn();
        $this->catalog->create('example.com', 'example-com');

        $response = $this->controller()->handle('POST', '/sites/example.com/crons-delete', $this->form([
            'cron_id' => '7',
        ]));

        self::assertSame(303, $response->status);
        self::assertSame('cron:delete', $this->privileged->last()['command']);
        self::assertStringContainsString('--id=7', $this->privileged->lastArguments());
        self::assertStringContainsString('--force', $this->privileged->lastArguments());
    }

    public function testUpdatingANonPhpSiteRunsSiteUpdateApp(): void
    {
        $this->signIn();
        $this->catalog->put(new SiteSummary(
            domain: 'static.example.com',
            siteUser: 'static-user',
            siteType: 'static',
            phpVersion: null,
            rootDirectory: 'public',
            phpFpmPort: null,
        ));

        $response = $this->controller()->handle('POST', '/sites/static.example.com/update-app', $this->form([
            'root_directory' => 'web',
            'http3' => '1',
        ]));

        self::assertSame(303, $response->status);
        self::assertSame('site:update:app', $this->privileged->last()['command']);
        self::assertStringContainsString('--domain=static.example.com', $this->privileged->lastArguments());
        self::assertStringContainsString('--root-directory=web', $this->privileged->lastArguments());
    }

    public function testTheRawVhostEditorIsAdminOnly(): void
    {
        $this->signIn('site-manager');
        $this->catalog->create('example.com', 'example-com');

        $response = $this->controller()->handle('GET', '/sites/example.com/vhost');

        self::assertSame(403, $response->status);
        self::assertStringContainsString('administrator', $response->body);
    }

    public function testSavingAVhostSendsTheFileOnStdin(): void
    {
        $this->signIn();
        $this->catalog->create('example.com', 'example-com');
        $vhost = "server {\n    server_name example.com;\n}\n";

        $response = $this->controller()->handle('POST', '/sites/example.com/vhost', $this->form([
            'vhost' => $vhost,
        ]));

        self::assertSame(303, $response->status);
        self::assertSame('site:vhost:save', $this->privileged->last()['command']);
        self::assertStringContainsString('--domain=example.com', $this->privileged->lastArguments());
        self::assertSame($vhost, $this->privileged->last()['input']);
    }

    public function testRequestingACertificateFromTheSitePageRunsTheSslCommand(): void
    {
        $this->signIn();
        $this->catalog->create('example.com', 'example-com');

        $response = $this->controller()->handle('POST', '/sites/example.com/ssl', $this->form([
            'email' => 'admin@example.com',
        ]));

        self::assertSame(303, $response->status);
        self::assertSame('site:ssl:install', $this->privileged->last()['command']);
        self::assertStringContainsString('--domain=example.com', $this->privileged->lastArguments());
        self::assertStringContainsString('--email=admin@example.com', $this->privileged->lastArguments());
    }

    private function signIn(string $role = 'admin'): void
    {
        $user = $this->users->create(
            'operator',
            'operator@example.com',
            password_hash('unused-panel-password-1', PASSWORD_BCRYPT, ['cost' => 4]),
            $role,
        );

        $this->session->login($user);
    }

    private function controller(?PrivilegedRunner $runner = null, ?AuthService $auth = null): SiteController
    {
        return new SiteController(
            $this->view(),
            $this->catalog,
            $runner ?? $this->privileged,
            $auth ?? $this->auth,
            $this->session,
        );
    }

    private function view(): View
    {
        return new View(
            $this->twig,
            new PanelStatus('0.1.0', '8.5.0', 'panel.example.com', true, PanelStatus::DATABASE_OK),
            $this->session,
        );
    }

    /**
     * A submitted create form. `null` removes a field, which is what a browser
     * sends for a checkbox the operator cleared.
     *
     * @param array<string, mixed> $fields
     *
     * @return array<string, mixed>
     */
    private function form(array $fields = []): array
    {
        $post = $fields + [
            '_token' => $this->session->csrfToken(),
            'domain' => 'example.com',
            'site_user' => '',
            'site_user_password' => self::PASSWORD,
            'php' => '8.4',
            'root_directory' => 'public',
            'http3' => '1',
            'ssh_key' => '',
        ];

        return array_filter($post, static fn (mixed $value): bool => $value !== null);
    }

    /**
     * Stands in for `ohctl`: it reads the argv the controller built and writes
     * the row the real command would have written, so a test asserts on the page
     * the operator sees *and* on the site's new state.
     */
    private function fakeOhctl(): void
    {
        $this->privileged = new RecordingPrivilegedRunner(function (string $command, array $arguments): CommandResult {
            $options = [];
            $flags = [];

            foreach ($arguments as $argument) {
                if (preg_match('/^--([a-z0-9-]+)(?:=(.*))?$/s', $argument, $match) !== 1) {
                    continue;
                }

                if (isset($match[2])) {
                    $options[$match[1]] = $match[2];
                } else {
                    $flags[] = $match[1];
                }
            }

            $domain = $options['domain'] ?? '';
            $site = $this->catalog->find($domain);
            $http3 = !in_array('no-http3', $flags, true);

            switch ($command) {
                case 'site:add:php':
                    $this->catalog->create(
                        $domain,
                        $options['site-user'] ?? '',
                        $options['php'] ?? DomainValidator::DEFAULT_PHP,
                        $options['root-directory'] ?? DomainValidator::DEFAULT_ROOT_DIRECTORY,
                        null,
                        $http3,
                    );
                    break;
                case 'site:update:php':
                    if ($site !== null) {
                        $this->store($site, $options['php'] ?? $site->phpVersion, $options['root-directory'] ?? $site->rootDirectory, $http3);
                    }
                    break;
                case 'site:suspend':
                    if ($site !== null) {
                        $this->store($site, $site->phpVersion, $site->rootDirectory, $site->http3, SiteSummary::STATUS_SUSPENDED);
                    }
                    break;
                case 'site:resume':
                    if ($site !== null) {
                        $this->store($site, $site->phpVersion, $site->rootDirectory, $site->http3, SiteSummary::STATUS_ACTIVE);
                    }
                    break;
                case 'site:delete':
                    $this->catalog->remove($domain);
                    break;
            }

            return new CommandResult(0);
        });
    }

    private function store(
        SiteSummary $site,
        string $phpVersion,
        string $rootDirectory,
        bool $http3,
        string $status = SiteSummary::STATUS_ACTIVE,
    ): void {
        $this->catalog->put(new SiteSummary(
            domain: $site->domain,
            siteUser: $site->siteUser,
            phpVersion: $phpVersion,
            rootDirectory: $rootDirectory,
            phpFpmPort: $site->phpFpmPort,
            http3: $http3,
            status: $status,
            createdAt: $site->createdAt,
        ));
    }

    private function suggestedPassword(string $body): string
    {
        $matched = preg_match('/name="site_user_password"[^>]*value="([^"]*)"/s', $body, $match);

        self::assertSame(1, $matched, 'The form must render a suggested password.');

        return html_entity_decode($match[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }
}
