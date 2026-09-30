<?php

namespace App\Console\Commands;

use App\Identity\FirstOwnerBootstrap;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use InvalidArgumentException;
use RuntimeException;

final class BootstrapFirstOwner extends Command
{
    // Remove only in a reviewed card proving first-login, email verification and mandatory Owner TOTP.
    private const FIRST_LOGIN_READY = false;

    protected $signature = 'crm:bootstrap-first-owner';

    protected $description = 'Create the first pending Owner once, from a trusted interactive terminal.';

    public function handle(FirstOwnerBootstrap $bootstrap): int
    {
        if (! $this->input->isInteractive() || ! defined('STDIN') || ! defined('STDOUT')
            || ! stream_isatty(STDIN) || ! stream_isatty(STDOUT)) {
            $this->error('Owner bootstrap requires a trusted interactive terminal; redirected output is refused.');

            return self::FAILURE;
        }

        if (! self::FIRST_LOGIN_READY) {
            $this->error('Owner bootstrap is disabled until first-login, email verification and mandatory Owner TOTP are implemented and reviewed.');

            return self::FAILURE;
        }

        $this->warn('This path closes permanently. Run only with the Owner present.');
        $database = (string) $this->ask('Confirm the exact target MariaDB database name');
        $nameAr = (string) $this->ask('Owner display name in Arabic');
        $nameEn = (string) $this->ask('Owner display name in English');
        $email = (string) $this->ask('Owner recovery email');
        $locale = $this->choice('Preferred language', ['ar', 'en'], 'ar');
        $this->table(['Database', 'Arabic name', 'English name', 'Email', 'Language'], [[$database, $nameAr, $nameEn, $email, $locale]]);
        if (! $this->confirm('Create the first Owner and permanently close bootstrap?', false)) {
            $this->info('Cancelled; no account was created.');

            return self::SUCCESS;
        }

        try {
            $credentials = $bootstrap->create($database, $nameAr, $nameEn, $email, $locale);
        } catch (QueryException) {
            // SQL exceptions may contain credential bindings. Never display them.
            $this->error('Database operation failed. No credentials are displayed; inspect bootstrap state before retrying.');

            return self::FAILURE;
        } catch (InvalidArgumentException|RuntimeException $error) {
            $this->error($error->getMessage());

            return self::FAILURE;
        }

        $this->info('Owner created in pending_first_login; no active session or privileges granted.');
        $this->line('Account code: '.$credentials['account_code']);
        $this->line('Temporary password: '.$credentials['temporary_password']);
        $this->warn('Displayed once. Hand it directly to the Owner; expires in 24 hours. Never put it in logs or screenshots.');

        return self::SUCCESS;
    }
}
