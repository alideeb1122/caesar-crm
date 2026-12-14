<?php

namespace App\Argo;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;
use Throwable;

/**
 * Each head's link to their own corporate mailbox (D-288). The mailbox username is the account's verified CRM email exactly,
 * and that address must belong to the company domain; nothing typed can name another mailbox. The mailbox password is
 * separate from the CRM sign-in password: it is typed in the authenticated settings form, checked against the fixed mail
 * server (IMAP sign-in with a discoverable Sent folder, then SMTP authentication), and stored only encrypted with APP_KEY.
 * It is never shown, flashed, logged, put in an exception message or audited. A link is usable only while its address is
 * still the account's verified email, so a changed or removed email fails closed until the head connects again.
 */
final class ArgoMailboxes
{
    public const SECRET_MAX = 256;

    public function __construct(private readonly ArgoAccess $access, private readonly ArgoMailServer $server) {}

    /** One printable ASCII address without spaces, as the finance recipients accept. */
    public static function safeAddress(string $email): bool
    {
        return strlen($email) <= 254 && preg_match('/[^\x21-\x7e]/', $email) !== 1 && filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
    }

    /** Whether $email is a safe address of the configured company domain. */
    public static function corporate(?string $email): bool
    {
        $domain = strtolower((string) config('argo.mail.domain'));

        return is_string($email) && $domain !== '' && self::safeAddress($email) && str_ends_with(strtolower($email), '@'.$domain);
    }

    /**
     * The head's identity and link, never the password.
     *
     * @return array{enabled: bool, identity: ?string, corporate: bool, linked: ?string, connected_at: ?string, usable: bool}
     */
    public function status(Session $session): array
    {
        return $this->access->asHead($session, fn (object $head): array => $this->describe($head));
    }

    /** Inside an authorized transaction: the same description for $head. */
    public function describe(object $head): array
    {
        $link = DB::connection('mariadb')->table('argo_mailboxes')->where('user_id', $head->id)->first(['email_address', 'connected_at']);
        $corporate = self::corporate($head->email);

        return ['enabled' => $this->server->enabled(), 'identity' => $head->email, 'corporate' => $corporate, 'linked' => $link?->email_address,
            'connected_at' => $link?->connected_at, 'usable' => $corporate && $link !== null && hash_equals($link->email_address, (string) $head->email)];
    }

    /** Checks the password against the mail server as the head's own address, then stores it encrypted. Nothing is sent. */
    public function connect(Session $session, #[SensitiveParameter] mixed $secret): void
    {
        if (! is_string($secret) || $secret === '' || strlen($secret) > self::SECRET_MAX || preg_match('/\A[\x20-\x7e]+\z/', $secret) !== 1) {
            throw ValidationException::withMessages(['mailbox_password' => __('argo.mailbox.password_invalid')]);
        }
        $email = $this->access->asHead($session, fn (object $head): ?string => $head->email);
        if (! $this->server->enabled()) {
            throw ValidationException::withMessages(['mailbox' => __('argo.mailbox.disabled')]);
        }
        if (! self::corporate($email)) {
            throw ValidationException::withMessages(['mailbox' => __('argo.mailbox.identity_missing', ['domain' => config('argo.mail.domain')])]);
        }
        $this->verify($email, $secret);
        $this->access->asHead($session, function (object $head) use ($email, $secret): void {
            if ($head->email !== $email) {
                throw ValidationException::withMessages(['mailbox' => __('argo.mailbox.identity_changed')]);
            }
            $database = DB::connection('mariadb');
            $now = $database->selectOne('SELECT UTC_TIMESTAMP(6) AS now')->now;
            $before = $database->table('argo_mailboxes')->where('user_id', $head->id)->lockForUpdate()->value('email_address');
            $database->table('argo_mailboxes')->upsert([['user_id' => $head->id, 'email_address' => $email, 'secret_encrypted' => Crypt::encryptString($secret),
                'connected_at' => $now, 'updated_at' => $now]], ['user_id'], ['email_address', 'secret_encrypted', 'connected_at', 'updated_at']);
            $this->audit($head, 'argo_mailbox.connected', $before === null ? null : ['email' => $before], ['email' => $email], $now);
        });
    }

    /** Removes the head's stored link and password; tickets and their outcomes stay as they are. */
    public function disconnect(Session $session): bool
    {
        return $this->access->asHead($session, function (object $head): bool {
            $database = DB::connection('mariadb');
            $before = $database->table('argo_mailboxes')->where('user_id', $head->id)->lockForUpdate()->value('email_address');
            if ($before === null) {
                return false;
            }
            $database->table('argo_mailboxes')->where('user_id', $head->id)->delete();
            $this->audit($head, 'argo_mailbox.disconnected', ['email' => $before], ['email' => null], $database->selectOne('SELECT UTC_TIMESTAMP(6) AS now')->now);

            return true;
        });
    }

    /**
     * The sending account's address and password at the moment of use, outside any transaction. The account must still be
     * active with this verified corporate email and a link to exactly that address; $expected, when given, is the address a
     * message was sent from, which a Sent copy must still match.
     *
     * @return array{email: string, secret: string, name_ar: string, name_en: string}
     *
     * @throws ArgoMailFailure transport_disabled, identity_changed, mailbox_missing or mailbox_unreadable
     */
    public function credentials(int $userId, ?string $expected = null): array
    {
        if (! $this->server->enabled()) {
            throw new ArgoMailFailure('transport_disabled');
        }
        $database = DB::connection('mariadb');
        $user = $database->table('users')->where('id', $userId)->where('status', 'active')->whereNotNull('recovery_email_verified_at')
            ->first(['recovery_email', 'display_name_ar', 'display_name_en']);
        $email = $user === null || $user->recovery_email === null ? null : strtolower((string) $user->recovery_email);
        if (! self::corporate($email) || ($expected !== null && ! hash_equals($expected, $email))) {
            throw new ArgoMailFailure('identity_changed');
        }
        $link = $database->table('argo_mailboxes')->where('user_id', $userId)->first(['email_address', 'secret_encrypted']);
        if ($link === null) {
            throw new ArgoMailFailure('mailbox_missing');
        }
        if (! hash_equals($link->email_address, $email)) {
            throw new ArgoMailFailure('identity_changed');
        }
        try {
            $secret = Crypt::decryptString($link->secret_encrypted);
        } catch (DecryptException) {
            throw new ArgoMailFailure('mailbox_unreadable');
        }

        return ['email' => $email, 'secret' => $secret, 'name_ar' => (string) $user->display_name_ar, 'name_en' => (string) $user->display_name_en];
    }

    /** IMAP sign-in with one discoverable Sent folder, then SMTP authentication; any failure refuses the link. */
    private function verify(string $email, #[SensitiveParameter] string $secret): void
    {
        $reason = null;
        $imap = $this->server->imap();
        try {
            $imap->open();
            $imap->login($email, $secret);
            $imap->sentFolder();
        } catch (ArgoMailFailure $failure) {
            $reason = $failure->reason;
        } catch (Throwable $error) {
            $reason = 'imap_unavailable';
            Log::warning('argo_mailbox_check_failed', ['exception' => $error::class]);
        } finally {
            $imap->close();
        }
        if ($reason === null) {
            $smtp = $this->server->smtp($email, $secret);
            try {
                $smtp->start();
            } catch (Throwable) {
                $reason = 'smtp_unavailable';
            } finally {
                try {
                    $smtp->stop();
                } catch (Throwable) {
                    // Nothing was sent; the connection simply ends.
                }
            }
        }
        if ($reason !== null) {
            Log::warning('argo_mailbox_check_refused', ['reason' => $reason]);
            throw ValidationException::withMessages(['mailbox' => __('argo.mailbox.check_failed.'.(in_array($reason, ['imap_login_failed', 'sent_folder_unknown', 'smtp_unavailable'], true) ? $reason : 'other'))]);
        }
    }

    private function audit(object $head, string $event, ?array $before, array $after, string $now): void
    {
        DB::connection('mariadb')->table('audit_events')->insert([
            'event_type' => $event, 'actor_user_id' => $head->id, 'actor_role_id' => $head->role_id, 'actor_department_id' => $head->department_id,
            'subject_type' => 'argo_mailbox', 'subject_id' => $head->id, 'department_id' => $head->department_id,
            'before_json' => $before === null ? null : json_encode($before, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            'after_json' => json_encode($after, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), 'result' => 'success', 'occurred_at' => $now,
        ]);
    }
}
