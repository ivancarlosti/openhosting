<?php

declare(strict_types=1);

/**
 * OpenHosting panel front controller.
 *
 * This is the file the panel vhosts fall back to (`try_files ... /index.php`);
 * without it nginx hands PHP-FPM a SCRIPT_FILENAME that does not exist and the
 * browser gets a 404 while the pool logs "Primary script unknown".
 *
 * Everything here is glue and every dependency is best effort: a panel whose
 * database is down still renders the page that says so.
 */

use OpenHosting\Auth\AuthService;
use OpenHosting\Auth\EventLog;
use OpenHosting\Auth\PhpSessionStorage;
use OpenHosting\Auth\Session;
use OpenHosting\Auth\SessionStore;
use OpenHosting\Auth\UserRepository;
use OpenHosting\Console\Application;
use OpenHosting\Cron\CronManager;
use OpenHosting\Database\Connection;
use OpenHosting\Database\CredentialCipher;
use OpenHosting\Database\DatabaseManager;
use OpenHosting\Panel\FrontController;
use OpenHosting\Panel\PanelResponse;
use OpenHosting\Panel\PanelStatus;
use OpenHosting\Panel\SiteController;
use OpenHosting\Panel\View;
use OpenHosting\Site\SiteRepository;
use OpenHosting\Support\Env;
use OpenHosting\System\SudoOhctl;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

$root = dirname(__DIR__);
$autoload = $root . '/vendor/autoload.php';

if (!is_file($autoload)) {
    http_response_code(500);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'OpenHosting dependencies are missing; run "composer install" in ' . $root . '.';
    exit;
}

require $autoload;

$cache = $root . '/var/cache/twig';
$twig = new Environment(new FilesystemLoader($root . '/resources/views'), [
    'autoescape' => 'html',
    'strict_variables' => true,
    'debug' => false,
    'cache' => is_dir($cache) && is_writable($cache) ? $cache : false,
]);

$ipAddress = isset($_SERVER['REMOTE_ADDR']) && is_string($_SERVER['REMOTE_ADDR'])
    ? $_SERVER['REMOTE_ADDR']
    : null;
$userAgent = isset($_SERVER['HTTP_USER_AGENT']) && is_string($_SERVER['HTTP_USER_AGENT'])
    ? substr($_SERVER['HTTP_USER_AGENT'], 0, 255)
    : null;

try {
    $env = Env::locate();
} catch (Throwable) {
    $env = null;
}

$pdo = null;

if ($env !== null) {
    try {
        $pdo = Connection::panel($env);
        $pdo->query('SELECT 1');
    } catch (Throwable $exception) {
        error_log('OpenHosting panel: database unavailable: ' . $exception->getMessage());
        $pdo = null;
    }
}

// DB-backed sessions in the panel `sessions` table; PHP's file sessions are the
// fallback so the error pages stay usable when MariaDB is unreachable.
$store = $pdo === null ? null : new SessionStore($pdo, $ipAddress, $userAgent);
$session = new Session(new PhpSessionStorage($store));

try {
    $session->start();

    $status = PanelStatus::fromEnv($env, $pdo, Application::VERSION);
    $cipher = $env === null ? null : CredentialCipher::fromEnv($env);
    $auth = $pdo === null ? null : new AuthService(new UserRepository($pdo), cipher: $cipher);
    $events = $pdo === null ? null : new EventLog($pdo);
    $catalog = $pdo === null ? null : new SiteRepository($pdo);
    $databases = DatabaseManager::open();
    $crons = CronManager::open();

    // The panel never touches nginx or passwd itself: /sites runs "sudo -n ohctl",
    // the same commands and the same validations an SSH session gets.
    $sites = $catalog === null
        ? null
        : new SiteController(
            new View($twig, $status, $session),
            $catalog,
            new SudoOhctl(),
            $auth,
            $session,
            $events,
            $databases,
            $crons,
        );

    $response = (new FrontController(
        $twig,
        $status,
        $auth,
        $session,
        $events,
        $sites,
        $catalog,
    ))->handle(
        isset($_SERVER['REQUEST_METHOD']) && is_string($_SERVER['REQUEST_METHOD']) ? $_SERVER['REQUEST_METHOD'] : 'GET',
        isset($_SERVER['REQUEST_URI']) && is_string($_SERVER['REQUEST_URI']) ? $_SERVER['REQUEST_URI'] : '/',
        $_POST,
        $ipAddress,
    );

    // Attribute the session row to the account that just signed in; PHP writes
    // the session when this script ends.
    $store?->bindUser($session->userId());
} catch (Throwable $exception) {
    error_log(sprintf(
        'OpenHosting panel: %s in %s:%d',
        $exception->getMessage(),
        $exception->getFile(),
        $exception->getLine(),
    ));

    $response = PanelResponse::html(
        '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><title>Panel error</title></head>'
        . '<body><h1>The panel hit an internal error</h1>'
        . '<p>Nothing was changed. The details are in /var/log/openhosting/panel-error.log.</p>'
        . '<p><a href="/">Try again</a></p></body></html>',
        500,
    );
}

$response->send();
