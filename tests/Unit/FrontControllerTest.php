<?php

declare(strict_types=1);

namespace OpenHosting\Tests\Unit;

use DateTimeImmutable;
use DateTimeZone;
use OpenHosting\Auth\AuthService;
use OpenHosting\Auth\PasswordHasher;
use OpenHosting\Auth\Session;
use OpenHosting\Auth\Totp;
use OpenHosting\Auth\User;
use OpenHosting\Database\CredentialCipher;
use OpenHosting\Panel\FrontController;
use OpenHosting\Panel\PanelStatus;
use OpenHosting\Tests\Support\ArraySessionStorage;
use OpenHosting\Tests\Support\InMemoryUserStore;
use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

final class FrontControllerTest extends TestCase
{
    private const PASSWORD = 'correct horse 42';

    private Environment $twig;

    private ArraySessionStorage $storage;

    private Session $session;

    private InMemoryUserStore $users;

    private AuthService $auth;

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
    }

    public function testTheRootRedirectsToSetupWhileNoAccountExists(): void
    {
        $response = $this->controller()->handle('GET', '/');

        self::assertSame(302, $response->status);
        self::assertSame('/setup', $response->headers['Location']);
    }

    public function testTheRootRedirectsToLoginOnceAnAccountExists(): void
    {
        $this->account();

        $response = $this->controller()->handle('GET', '/');

        self::assertSame(302, $response->status);
        self::assertSame('/login', $response->headers['Location']);
    }

    public function testTheLoginPageRendersTheFormWithACsrfToken(): void
    {
        $this->account();

        $response = $this->controller()->handle('GET', '/login');

        self::assertSame(200, $response->status);
        self::assertStringContainsString('name="password"', $response->body);
        self::assertStringContainsString('name="_token"', $response->body);
        self::assertStringContainsString($this->session->csrfToken(), $response->body);
        self::assertSame('no-store, max-age=0', $response->headers['Cache-Control']);
    }

    public function testASuccessfulSignInStoresTheSessionAndRedirects(): void
    {
        $this->account();

        $response = $this->controller()->handle('POST', '/login', $this->credentials(self::PASSWORD));

        self::assertSame(303, $response->status);
        self::assertSame('/', $response->headers['Location']);
        self::assertTrue($this->session->isAuthenticated());
        self::assertSame('admin', $this->session->username());
        self::assertSame(1, $this->storage->regenerations());
    }

    public function testTheDashboardRendersForASignedInUser(): void
    {
        $this->account();
        $this->controller()->handle('POST', '/login', $this->credentials(self::PASSWORD));

        $response = $this->controller()->handle('GET', '/');

        self::assertSame(200, $response->status);
        self::assertStringContainsString('Signed in as admin', $response->body);
        self::assertStringContainsString('OpenHosting', $response->body);
    }

    public function testAWrongPasswordAnswers401WithTheGenericMessage(): void
    {
        $this->account();

        $response = $this->controller()->handle('POST', '/login', $this->credentials('wrong password'));

        self::assertSame(401, $response->status);
        self::assertStringContainsString('did not match our records', $response->body);
        self::assertFalse($this->session->isAuthenticated());
    }

    public function testASignInWithoutTheCsrfTokenIsRefused(): void
    {
        $this->account();

        $response = $this->controller()->handle('POST', '/login', [
            'login' => 'admin',
            'password' => self::PASSWORD,
        ]);

        self::assertSame(400, $response->status);
        self::assertFalse($this->session->isAuthenticated());
    }

    public function testRepeatedFailuresAnswerTooManyRequests(): void
    {
        $this->account();
        $controller = $this->controller();
        $response = null;

        for ($i = 0; $i < AuthService::MAX_ATTEMPTS; $i++) {
            $response = $controller->handle('POST', '/login', $this->credentials('wrong password'));
        }

        self::assertSame(429, $response?->status);
        self::assertStringContainsString('Try again in 15 minute(s)', $response?->body ?? '');
    }

    public function testTheSetupWizardCreatesTheFirstAdministrator(): void
    {
        $response = $this->controller()->handle('POST', '/setup', [
            '_token' => $this->session->csrfToken(),
            'username' => 'Jane',
            'email' => 'jane@example.com',
            'password' => 'a-long-secret-1',
            'password_confirmation' => 'a-long-secret-1',
        ]);

        self::assertSame(303, $response->status);
        self::assertSame('/', $response->headers['Location']);
        self::assertTrue($this->session->isAuthenticated());
        self::assertSame('jane', $this->session->username());
        self::assertSame('admin', $this->users->findById(1)?->role);
    }

    public function testTheSetupWizardRejectsAWeakPassword(): void
    {
        $response = $this->controller()->handle('POST', '/setup', [
            '_token' => $this->session->csrfToken(),
            'username' => 'jane',
            'email' => 'jane@example.com',
            'password' => 'short',
            'password_confirmation' => 'short',
        ]);

        self::assertSame(422, $response->status);
        self::assertStringContainsString('use at least 12 characters', $response->body);
        self::assertSame(0, $this->users->count());
    }

    public function testTheSetupWizardRejectsAMismatchedConfirmation(): void
    {
        $response = $this->controller()->handle('POST', '/setup', [
            '_token' => $this->session->csrfToken(),
            'username' => 'jane',
            'email' => 'jane@example.com',
            'password' => 'a-long-secret-1',
            'password_confirmation' => 'a-long-secret-2',
        ]);

        self::assertSame(422, $response->status);
        self::assertStringContainsString('The two passwords do not match', $response->body);
    }

    public function testTheSetupWizardDisappearsOnceThereIsAnAccount(): void
    {
        $this->account();

        self::assertSame(404, $this->controller()->handle('GET', '/setup')->status);
        self::assertSame(404, $this->controller()->handle('POST', '/setup', [])->status);
    }

    public function testAnEmptyPanelIsSentToTheSetupWizard(): void
    {
        self::assertSame('/setup', $this->controller()->handle('GET', '/login')->headers['Location']);
    }

    public function testSigningOutDestroysTheSession(): void
    {
        $this->account();
        $this->controller()->handle('POST', '/login', $this->credentials(self::PASSWORD));
        $token = $this->session->csrfToken();

        $response = $this->controller()->handle('POST', '/logout', ['_token' => $token]);

        self::assertSame(303, $response->status);
        self::assertSame('/login', $response->headers['Location']);
        self::assertFalse($this->session->isAuthenticated());
        self::assertTrue($this->storage->isDestroyed());
    }

    public function testSigningOutWithoutTheCsrfTokenIsRefused(): void
    {
        $this->account();
        $this->controller()->handle('POST', '/login', $this->credentials(self::PASSWORD));

        $response = $this->controller()->handle('POST', '/logout', []);

        self::assertSame(400, $response->status);
        self::assertTrue($this->session->isAuthenticated());
    }

    public function testHealthAnswersJsonWithoutASession(): void
    {
        $response = $this->controller()->handle('GET', '/health');

        self::assertSame(200, $response->status);
        self::assertSame('application/json; charset=utf-8', $response->headers['Content-Type']);
        self::assertStringContainsString('"status":"ok"', $response->body);
        self::assertStringContainsString('"database":"ok"', $response->body);
    }

    public function testUnknownPagesAnswer404(): void
    {
        $response = $this->controller()->handle('GET', '/nope');

        self::assertSame(404, $response->status);
        self::assertStringContainsString('No panel page is registered at &quot;/nope&quot;', $response->body);
    }

    public function testUnsupportedMethodsAnswer405WithAnAllowHeader(): void
    {
        $response = $this->controller()->handle('GET', '/logout');

        self::assertSame(405, $response->status);
        self::assertSame('POST', $response->headers['Allow']);

        $delete = $this->controller()->handle('DELETE', '/');

        self::assertSame(405, $delete->status);
        self::assertSame('GET, HEAD, POST', $delete->headers['Allow']);
    }

    public function testWithoutADatabaseTheUiExplainsInsteadOfCrashing(): void
    {
        $controller = $this->controller(null, true);

        self::assertSame(503, $controller->handle('GET', '/')->status);
        self::assertStringContainsString('cannot reach its MariaDB database', $controller->handle('GET', '/login')->body);
        // /health still answers: it is what tells the operator the database is down.
        self::assertSame(200, $controller->handle('GET', '/health')->status);
    }

    public function testQueryStringsAndTrailingSlashesAreIgnored(): void
    {
        $this->account();

        self::assertSame(200, $this->controller()->handle('GET', '/login/?next=%2F')->status);
    }

    /**
     * @param array<string, mixed> $post
     *
     * @return array<string, mixed>
     */
    public function testATotpAccountNeedsTheSecondFactorBeforeTheSessionIsAuthenticated(): void
    {
        $user = $this->account();
        $secret = Totp::generateSecret();
        $auth = new AuthService(
            $this->users,
            new PasswordHasher(),
            fn (): DateTimeImmutable => $this->now,
            new CredentialCipher(str_repeat('k', 32)),
        );
        $auth->enableTotp($user->id, $secret, Totp::code($secret, $this->now->getTimestamp()));

        $first = $this->controller($auth)->handle('POST', '/login', $this->credentials(self::PASSWORD));

        self::assertSame(200, $first->status);
        self::assertStringContainsString('Two-factor authentication', $first->body);
        self::assertFalse($this->session->isAuthenticated());

        $wrong = $this->controller($auth)->handle('POST', '/login', [
            '_token' => $this->session->csrfToken(),
            'otp' => '000000',
        ]);

        self::assertSame(401, $wrong->status);
        self::assertFalse($this->session->isAuthenticated());

        $good = $this->controller($auth)->handle('POST', '/login', [
            '_token' => $this->session->csrfToken(),
            'otp' => Totp::code($secret, $this->now->getTimestamp()),
        ]);

        self::assertSame(303, $good->status);
        self::assertTrue($this->session->isAuthenticated());
    }

    private function credentials(string $password, array $post = []): array
    {
        return $post + [
            '_token' => $this->session->csrfToken(),
            'login' => 'admin',
            'password' => $password,
        ];
    }

    private function account(): User
    {
        return $this->users->create(
            'admin',
            'admin@example.com',
            password_hash(self::PASSWORD, PASSWORD_BCRYPT, ['cost' => 4]),
            'admin',
        );
    }

    private function controller(?AuthService $auth = null, bool $withoutDatabase = false): FrontController
    {
        return new FrontController(
            $this->twig,
            new PanelStatus('0.1.0', '8.5.0', 'panel.example.com', true, PanelStatus::DATABASE_OK),
            $withoutDatabase ? null : ($auth ?? $this->auth),
            $this->session,
        );
    }
}
