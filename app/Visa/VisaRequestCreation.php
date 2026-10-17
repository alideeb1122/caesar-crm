<?php

namespace App\Visa;

use App\Identity\UserSessionRows;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

/**
 * Idempotent employee visa request creation (D-139..D-168, D-249). Order:
 * authorize -> normalize -> locked replay/catalog precheck -> reserve VIS outside any transaction -> stage files once ->
 * locked save (re-authorize, re-check replay and catalog, insert everything with the command and audit) -> keep or discard files.
 * The request is saved as submitted/preparing with pending_scan files; nothing here makes it ready, available or financial.
 */
final class VisaRequestCreation
{
    public const COMMAND = 'visa_request.create';

    /** D-167/shared model: a fixed server scope for creation, since no record exists yet. */
    public const SCOPE = 'new';

    /** Keep five cohesive stage dependencies explicit rather than hide them in an artificial service bag. */
    public function __construct(
        private readonly EmployeeVisaAccess $access,
        private readonly VisaRequestInput $input,
        private readonly VisaPendingUploads $uploads,
        private readonly VisaRequestNumbers $numbers,
        private readonly UserSessionRows $digests,
    ) {}

    /** @return array{public_id: string, replayed: bool} */
    public function create(Session $session, string $idempotencyKey, array $input, mixed $files): array
    {
        $this->access->asEmployee($session, fn (): null => null);
        if (preg_match('/\A[A-Za-z0-9-]{16,64}\z/', $idempotencyKey) !== 1) {
            throw ValidationException::withMessages(['idempotency_key' => [__('visa_request.idempotency_key')]]);
        }
        $values = $this->input->normalize($input);
        $inspected = $this->uploads->inspect($files);
        $hash = $this->payloadHash($values, $inspected);

        $replay = $this->access->asEmployee($session, function (object $user) use ($idempotencyKey, $hash, $values): ?array {
            $prior = $this->priorResult($user, $idempotencyKey, $hash);
            if ($prior === null) {
                $this->catalog($values);
            }

            return $prior;
        });
        if ($replay !== null) {
            return $replay;
        }

        $command = ['key' => $idempotencyKey, 'hash' => $hash, 'public_id' => $this->numbers->reserve(), 'values' => $values, 'files' => $inspected];
        $command['storage_keys'] = $this->uploads->stage($inspected);

        // 'running' while a callback attempt may still be rolled back; 'completed' once it returned and commit was attempted.
        $phase = 'pending';
        try {
            $result = $this->access->asEmployee($session, function (object $user) use (&$phase, $command): array {
                $phase = 'running';
                $result = $this->priorResult($user, $command['key'], $command['hash']) ?? $this->save($user, $command);
                $phase = 'completed';

                return $result;
            });
        } catch (Throwable $error) {
            if ($phase === 'completed') {
                // Commit or an after-commit step failed: the rows may be committed, so the private bytes are kept.
                throw $error;
            }
            $this->uploads->discardAfterFailure($command['storage_keys'], $error);
        }
        if ($result['replayed'] && $result['public_id'] !== $command['public_id']) {
            // Another identical command committed first; only this invocation's unused copies are removed.
            $this->uploads->discard($command['storage_keys']);
        }

        return $result;
    }

    private function payloadHash(array $values, array $inspected): string
    {
        $files = array_map(fn (array $file): array => [$file['original_name'], $file['mime_type'], $file['size_bytes'], $file['sha256']], $inspected);
        $canonical = json_encode(['request' => $values, 'files' => $files], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return $this->digests->digest('caesar:command:'.self::COMMAND.':v1', $canonical);
    }

    /** Same actor/key: identical payload returns the committed request through the real transition FK; a different payload is refused. */
    private function priorResult(object $user, string $key, string $hash): ?array
    {
        $database = DB::connection('mariadb');
        $attempt = $database->table('command_attempts')->where('actor_user_id', $user->id)->where('command_type', self::COMMAND)
            ->where('scope_key', self::SCOPE)->where('idempotency_key', $key)->lockForUpdate()
            ->first(['id', 'payload_hash', 'state', 'result_kind', 'result_id']);
        if ($attempt === null) {
            return null;
        }
        if (! hash_equals($attempt->payload_hash, $hash)) {
            throw ValidationException::withMessages(['idempotency_key' => [__('visa_request.idempotency_conflict')]]);
        }
        if ($attempt->state !== 'completed') {
            throw ValidationException::withMessages(['idempotency_key' => [__('visa_request.idempotency_pending')]]);
        }
        $request = $database->table('visa_state_transitions')->join('visa_requests', 'visa_requests.id', '=', 'visa_state_transitions.visa_request_id')
            ->where('visa_state_transitions.command_id', $attempt->id)->where('visa_requests.creator_user_id', $user->id)
            ->first(['visa_requests.id', 'visa_requests.public_id']);
        if ($request === null || $attempt->result_kind !== 'visa_request' || (int) $attempt->result_id !== (int) $request->id) {
            throw new RuntimeException('Visa create command result is inconsistent.');
        }

        return ['public_id' => $request->public_id, 'replayed' => true];
    }

    /** Shared locks in the catalog's own order (country, then type/service), then supplier; returns snapshot columns. */
    private function catalog(array $values): array
    {
        $database = DB::connection('mariadb');
        $row = function (string $table, ?int $id, string $field, array $extra = []) use ($database): ?object {
            if ($id === null) {
                return null;
            }
            $found = $database->table($table)->where('id', $id)->sharedLock()->first(['id', 'name_ar', 'name_en', 'status', ...$extra]);
            if ($found === null || $found->status !== 'active') {
                throw ValidationException::withMessages([$field => [__('visa_request.inactive')]]);
            }

            return $found;
        };
        $country = $row('visa_countries', $values['country_id'], 'country_id');
        $type = $row('visa_types', $values['visa_type_id'], 'visa_type_id', ['country_id']);
        $service = $row('visa_services', $values['service_id'], 'service_id', ['country_id', 'requires_transport_route']);
        $supplier = $row('visa_suppliers', $values['supplier_id'], 'supplier_id');
        foreach (['visa_type_id' => $type, 'service_id' => $service] as $field => $child) {
            if ($child !== null && (int) $child->country_id !== (int) $country->id) {
                throw ValidationException::withMessages([$field => [__('visa_request.wrong_country')]]);
            }
        }

        $route = $service !== null && (int) $service->requires_transport_route === 1;
        if ($route) {
            foreach (['transport_from', 'transport_to'] as $field) {
                if ($values[$field] === null) {
                    throw ValidationException::withMessages([$field => [__('visa_request.required')]]);
                }
            }
            // Same comparison as the stored CHECK (utf8mb4_unicode_ci), so the employee gets a field error, not a SQL failure.
            $same = $database->selectOne('SELECT CONVERT(? USING utf8mb4) COLLATE utf8mb4_unicode_ci = CONVERT(? USING utf8mb4) COLLATE utf8mb4_unicode_ci AS same',
                [$values['transport_from'], $values['transport_to']])->same;
            if ((int) $same === 1) {
                throw ValidationException::withMessages(['transport_to' => [__('visa_request.route_same')]]);
            }
        } else {
            foreach (['transport_from', 'transport_to'] as $field) {
                if ($values[$field] !== null) {
                    throw ValidationException::withMessages([$field => [__('visa_request.not_allowed')]]);
                }
            }
        }

        $names = fn (?object $item, string $prefix): array => [
            "{$prefix}_name_ar_snapshot" => $item?->name_ar, "{$prefix}_name_en_snapshot" => $item?->name_en,
        ];

        return $names($country, 'country') + $names($type, 'visa_type') + $names($service, 'service') + $names($supplier, 'supplier')
            + ['requires_transport_route_snapshot' => $route ? 1 : 0];
    }

    /**
     * One atomic save inside the caller's locked transaction.
     *
     * @param  array{key: string, hash: string, public_id: string, values: array, files: list<array>, storage_keys: list<string>}  $command
     */
    private function save(object $user, array $command): array
    {
        $database = DB::connection('mariadb');
        $now = $database->selectOne('SELECT UTC_TIMESTAMP(6) AS now')->now;
        $fields = array_diff_key($command['values'], ['passports' => true]) + $this->catalog($command['values']);
        $requestId = (int) $database->table('visa_requests')->insertGetId($fields + [
            'public_id' => $command['public_id'], 'creator_user_id' => $user->id, 'department_id' => $user->current_department_id,
            'status' => 'submitted', 'preparation_status' => 'preparing', 'current_version' => 1, 'created_at' => $now, 'updated_at' => $now,
        ]);
        foreach ($command['values']['passports'] as $index => $passport) {
            $database->table('visa_travelers')->insert($passport + ['visa_request_id' => $requestId, 'display_order' => $index + 1]);
        }
        $attachmentIds = $this->insertPendingAttachments($user, $requestId, $command);
        $this->insertInitialVersion($user, $requestId, [
            'fields' => $fields, 'passports' => $command['values']['passports'], 'attachment_ids' => $attachmentIds,
        ], $now);
        $this->recordCommandAndTransition($user, $requestId, $command, $now);
        $this->audit($user, $requestId, $command, $now);

        return ['public_id' => $command['public_id'], 'replayed' => false];
    }

    /** @return list<int> attachment IDs in submitted order */
    private function insertPendingAttachments(object $user, int $requestId, array $command): array
    {
        $ids = [];
        foreach ($command['files'] as $index => $file) {
            $ids[] = (int) DB::connection('mariadb')->table('visa_attachments')->insertGetId([
                'visa_request_id' => $requestId, 'attachment_context' => 'approved', 'storage_key' => $command['storage_keys'][$index],
                'original_name' => $file['original_name'], 'safe_name' => $file['safe_name'], 'mime_type' => $file['mime_type'],
                'size_bytes' => $file['size_bytes'], 'sha256' => $file['sha256'], 'scan_status' => 'pending_scan', 'uploaded_by_user_id' => $user->id,
            ]);
        }

        return $ids;
    }

    /** Version 1 records the creator as author of the submitted data; it is not a manager approval. */
    private function insertInitialVersion(object $user, int $requestId, array $snapshot, string $now): void
    {
        DB::connection('mariadb')->table('visa_request_versions')->insert([
            'visa_request_id' => $requestId, 'version_number' => 1,
            'approved_snapshot' => json_encode($snapshot['fields'] + ['status' => 'submitted'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'traveler_passports_snapshot' => json_encode(array_column($snapshot['passports'], 'normalized_passport_number'), JSON_THROW_ON_ERROR),
            'attachment_ids_snapshot' => json_encode($snapshot['attachment_ids'], JSON_THROW_ON_ERROR),
            'source_kind' => 'employee_create', 'source_id' => null, 'approved_by_user_id' => $user->id, 'approved_at' => $now, 'locked_at' => null,
        ]);
    }

    /** The completed command and the initial NULL -> submitted transition that references it. */
    private function recordCommandAndTransition(object $user, int $requestId, array $command, string $now): void
    {
        $database = DB::connection('mariadb');
        $commandId = (int) $database->table('command_attempts')->insertGetId([
            'actor_user_id' => $user->id, 'command_type' => self::COMMAND, 'scope_key' => self::SCOPE, 'idempotency_key' => $command['key'],
            'payload_hash' => $command['hash'], 'state' => 'completed', 'result_kind' => 'visa_request', 'result_id' => $requestId,
            'created_at' => $now, 'completed_at' => $now,
        ]);
        $database->table('visa_state_transitions')->insert([
            'visa_request_id' => $requestId, 'from_status' => null, 'to_status' => 'submitted', 'event_type' => 'created',
            'source_kind' => null, 'source_id' => null, 'actor_user_id' => $user->id, 'actor_role_snapshot' => 'employee',
            'reason' => null, 'occurred_at' => $now, 'command_id' => $commandId,
        ]);
    }

    /** Bounded allowlist: identifiers, mode, states and counts only; no customer, passport, phone or file data. */
    private function audit(object $user, int $requestId, array $command, string $now): void
    {
        DB::connection('mariadb')->table('audit_events')->insert([
            'event_type' => 'visa_request.created', 'actor_user_id' => $user->id, 'actor_role_id' => $user->current_role_id,
            'actor_department_id' => $user->current_department_id, 'subject_type' => 'visa_request', 'subject_id' => $requestId,
            'department_id' => $user->current_department_id,
            'after_json' => json_encode([
                'public_id' => $command['public_id'], 'request_mode' => $command['values']['request_mode'], 'status' => 'submitted',
                'preparation_status' => 'preparing', 'traveler_count' => count($command['values']['passports']),
                'attachment_count' => count($command['files']), 'version' => 1,
            ], JSON_THROW_ON_ERROR),
            'result' => 'success', 'occurred_at' => $now,
        ]);
    }
}
