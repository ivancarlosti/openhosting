<?php

declare(strict_types=1);

namespace OpenHosting\Console\Command;

use InvalidArgumentException;
use OpenHosting\Auth\AccountValidator;
use OpenHosting\Auth\AuthService;
use OpenHosting\Auth\UserRepository;
use OpenHosting\Database\Connection;
use OpenHosting\Support\Env;
use PDOException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

/**
 * Creates a panel account without a browser.
 *
 * Two use cases drive this: a scripted install (`printf '%s' "$PW" | sudo ohctl
 * user:create --username=admin --email=you@example.com`) and recovery when the
 * only administrator locked itself out, because the lockout lives in the
 * database and cannot be bypassed from the login form.
 *
 * The password is never an option: argv is world-readable in /proc.
 */
#[AsCommand(
    name: 'user:create',
    description: 'Create a panel account (reads the password from stdin)',
)]
final class UserCreateCommand extends Command
{
    protected function configure(): void
    {
        $this
            ->addOption('username', null, InputOption::VALUE_REQUIRED, 'Account name, 3-64 chars: a-z, 0-9, dot, dash, underscore')
            ->addOption('email', null, InputOption::VALUE_REQUIRED, 'E-mail address of the account')
            ->addOption('role', null, InputOption::VALUE_REQUIRED, 'admin, site-manager or user', 'admin')
            ->addOption('env-file', null, InputOption::VALUE_REQUIRED, 'Path to the .env file');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        try {
            $username = $this->requiredString($input, 'username');
            $email = $this->requiredString($input, 'email');
            $role = AccountValidator::assertRole($this->optionString($input, 'role', 'admin'));
            $envFile = $input->getOption('env-file');

            $pdo = Connection::fromEnv(Env::locate(is_string($envFile) ? $envFile : null));
            $auth = new AuthService(new UserRepository($pdo));

            $password = $this->readPassword($input, $io);
            $user = $auth->createAccount($username, $email, $password, $role);
        } catch (PDOException $exception) {
            // 1062: the unique index on username/email. Say so in words instead
            // of printing the driver message to an administrator.
            $io->error(($exception->errorInfo[1] ?? null) === 1062
                ? 'An account with that username or e-mail address already exists.'
                : $exception->getMessage());

            return Command::FAILURE;
        } catch (Throwable $exception) {
            $io->error($exception->getMessage());

            return Command::FAILURE;
        }

        $io->table(['Account', 'Value'], [
            ['ID', (string) $user->id],
            ['Username', $user->username],
            ['E-mail', $user->email],
            ['Role', $user->role],
            ['Status', $user->status],
        ]);
        $io->success(sprintf('Account "%s" can sign in to the panel now.', $user->username));

        return Command::SUCCESS;
    }

    private function readPassword(InputInterface $input, SymfonyStyle $io): string
    {
        $password = '';

        if (!stream_isatty(STDIN)) {
            // Piped stdin wins: `printf '%s' "$PW" | sudo ohctl user:create ...`
            // is the documented interface, and it is what scripts use.
            $contents = stream_get_contents(STDIN);
            $password = is_string($contents) ? rtrim($contents, "\r\n") : '';
        } elseif ($input->isInteractive()) {
            /** @var string|null $answer */
            $answer = $io->askHidden('Password (at least 12 characters)');
            $password = is_string($answer) ? $answer : '';
        }

        if ($password === '') {
            throw new InvalidArgumentException(
                "No password was provided. Pipe it in instead of putting it on the command line:\n"
                . "  printf '%s' \"\$OH_ADMIN_PASSWORD\" | sudo ohctl user:create --username=admin --email=you@example.com",
            );
        }

        return $password;
    }

    private function requiredString(InputInterface $input, string $name): string
    {
        $value = $input->getOption($name);

        if (!is_string($value) || trim($value) === '') {
            throw new InvalidArgumentException(sprintf('The --%s option is required.', $name));
        }

        return trim($value);
    }

    private function optionString(InputInterface $input, string $name, string $default): string
    {
        $value = $input->getOption($name);

        return is_string($value) && trim($value) !== '' ? trim($value) : $default;
    }
}
