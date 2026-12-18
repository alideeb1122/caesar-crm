<?php

namespace App\ArgoWorkspace;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** ARGO-SPACE-1: shared row locking, stale-write and input rules of the Owner's Argo access writers. */
final class AccessRows
{
    /** The row locked for update; a missing row is 404 and a version other than the one the form was based on is stale. */
    public static function lock(string $table, int $id, ?int $version = null): object
    {
        $row = DB::connection('mariadb')->table($table)->where('id', $id)->lockForUpdate()->first();
        if ($row === null) {
            throw new NotFoundHttpException;
        }
        if ($version !== null && (int) $row->version !== $version) {
            throw self::stale();
        }

        return $row;
    }

    public static function stale(): ValidationException
    {
        return ValidationException::withMessages(['version' => __('argo_workspace.stale')]);
    }

    /** One trimmed display name of 1..120 characters without control characters. */
    public static function name(mixed $value, string $field): string
    {
        $name = is_string($value) ? trim($value) : '';
        if ($name === '' || mb_strlen($name) > 120 || preg_match('/[[:cntrl:]]/u', $name) === 1) {
            throw ValidationException::withMessages([$field => __('argo_workspace.invalid_name')]);
        }

        return $name;
    }

    /** An optional reason of up to 500 characters, or a required one. */
    public static function reason(mixed $value, bool $required): ?string
    {
        $reason = is_string($value) ? trim($value) : '';
        if ($reason === '' && ! $required) {
            return null;
        }
        if ($reason === '' || mb_strlen($reason) > 500) {
            throw ValidationException::withMessages(['reason' => __('argo_workspace.invalid_reason')]);
        }

        return $reason;
    }

    public static function id(mixed $value): ?int
    {
        return is_scalar($value) && preg_match('/^[1-9][0-9]{0,17}$/', (string) $value) === 1 ? (int) $value : null;
    }

    /** @return list<string> submitted permission keys as strings; unknown ones are kept so the rules can name them */
    public static function keys(mixed $value): array
    {
        return is_array($value) ? array_values(array_unique(array_map('strval', array_filter($value, 'is_scalar')))) : [];
    }

    /** @return list<string> */
    public static function decode(?string $json): array
    {
        $keys = $json === null ? [] : json_decode($json, true);

        return is_array($keys) ? array_values($keys) : [];
    }

    /** The token a save must echo: proof the Owner previewed exactly this state, of this subject version. */
    public static function token(string $subject, ?int $id, ?int $version, array $state): string
    {
        // Changing a role changes an outstanding grant preview, and vice versa.
        $database = DB::connection('mariadb');
        $dependencies = match (true) {
            $subject === 'grant' => $database->table('argo_roles')->where('id', $state['role_id'])->sharedLock()->value('version'),
            $subject === 'role' && $id !== null => $database->table('argo_grants')->where('role_id', $id)->where('status', 'active')
                ->orderBy('id')->sharedLock()->pluck('version', 'id')->all(),
            default => null,
        };

        return hash_hmac('sha256', json_encode([$subject, $id, $version, $state, $dependencies], JSON_THROW_ON_ERROR), 'argo-access-preview:'.config('app.key'));
    }

    /** @param list<array{0: string, 1: array<string, string>}> $problems */
    public static function refuse(array $problems, string $field = 'permissions'): never
    {
        throw ValidationException::withMessages([$field => array_map([self::class, 'message'], $problems)]);
    }

    /** @param array{0: string, 1: array<string, string>} $problem */
    public static function message(array $problem): string
    {
        [$key, $replace] = $problem;
        foreach (['permission', 'needed', 'other'] as $name) {
            if (isset($replace[$name])) {
                $replace[$name] = __('argo_workspace.permissions.'.$replace[$name]);
            }
        }

        return __($key, $replace);
    }
}
