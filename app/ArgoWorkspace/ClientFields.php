<?php

namespace App\ArgoWorkspace;

use Illuminate\Validation\ValidationException;

/**
 * ARGO-SPACE-2: the original Argo client profile (DEFAULT_SCHEMA and validateClient) as pure rules. The 22 fields keep
 * their original order and option values; option fields store the original Arabic text, so English only changes the label.
 * A select accepts a listed option or the value the record already holds (the original kept custom values that way).
 * Scope fields (branch, team, assignee, parent) need the database and the reader's grants and are checked by
 * ClientCommands; here they are only parsed.
 */
final class ClientFields
{
    /** column => [original key, kind, maximum length] in the original order. */
    public const FIELDS = [
        'name' => ['name', 'text', 200],
        'external_id' => ['externalId', 'text', 100],
        'type' => ['type', 'select', 150],
        'stage' => ['stage', 'select', 150],
        'country' => ['country', 'select', 150],
        'city' => ['city', 'text', 150],
        'branch_id' => ['branch', 'branch', null],
        'owner_name' => ['owner', 'text', 150],
        'assigned_user_id' => ['assignedTo', 'staff', null],
        'source' => ['source', 'select', 150],
        'parent_id' => ['parentId', 'parent', null],
        'contact' => ['contact', 'text', 150],
        'phone' => ['phone', 'tel', 60],
        'email' => ['email', 'email', 254],
        'priority' => ['priority', 'select', 150],
        'registered_on' => ['registered', 'date', null],
        'contracted_on' => ['contracted', 'date', null],
        'first_issue_on' => ['firstIssue', 'date', null],
        'last_issue_on' => ['lastIssue', 'date', null],
        'followup_on' => ['followup', 'date', null],
        'reason' => ['reason', 'textarea', 4000],
        'notes' => ['notes', 'textarea', 4000],
    ];

    /** The original default options; the first type and stage are the defaults of a new record. */
    public const OPTIONS = [
        'type' => ['وكالة سفر', 'موزّع رئيسي', 'وكالة فرعية', 'شركة / مؤسسة', 'عميل مباشر', 'شريك API'],
        'stage' => ['عميل محتمل', 'تم التواصل', 'تفاوض', 'تم التعاقد', 'تدريب / ديمو', 'تمويل الرصيد', 'أول إصدار', 'متابعة الاستخدام', 'مفقود'],
        'country' => ['الإمارات', 'سوريا', 'العراق', 'تركيا', 'ماليزيا', 'إندونيسيا', 'جورجيا'],
        'source' => ['تسجيل المنصة', 'اتصال مباشر', 'إحالة', 'زيارة ميدانية', 'حملة تسويقية'],
        'priority' => ['عادية', 'عالية', 'منخفضة'],
    ];

    public const ACTIVITY = ['active', 'inactive'];

    /** The original directory filters: the three primary ones first, then the extra ones. */
    public const FILTERS = ['type', 'stage', 'country', 'owner_name', 'branch_id', 'source', 'priority'];

    /**
     * The plain profile values of a save, keyed by column, without the scope fields. Empty text is null; an empty type or
     * stage keeps the current value or takes the first option. Refusals name the column.
     *
     * ARGO-CLOSE-20: an issue date may not be after today, except a stored one left unchanged (shown as needing review,
     * never silently changed). The next follow-up is a task: a new client's date is checked here and becomes its first
     * task (FollowUps::first); an edit keeps the stored legacy date and ignores the input.
     *
     * @return array<string, string|null>
     */
    public static function values(array $input, ?object $old, ?string $today = null): array
    {
        $today ??= ClientRules::today();
        $values = [];
        $errors = [];
        foreach (self::FIELDS as $column => [, $kind, $max]) {
            if (in_array($kind, ['branch', 'staff', 'parent'], true)) {
                continue;
            }
            $value = self::text($input[$column] ?? null, $kind === 'textarea', $column);
            if ($value !== null && $max !== null && mb_strlen($value) > $max) {
                $errors[$column] = __('argo_clients.errors.too_long', ['max' => $max]);
            } elseif ($kind === 'select') {
                if ($value === null && in_array($column, ['type', 'stage'], true)) {
                    $value = $old?->{$column} ?? self::OPTIONS[$column][0];
                }
                if ($value !== null && ! in_array($value, self::OPTIONS[$column], true) && $value !== ($old?->{$column} ?? null)) {
                    $errors[$column] = __('argo_clients.errors.option');
                }
            } elseif ($kind === 'date' && $value !== null && ! self::date($value)) {
                $errors[$column] = __('argo_clients.errors.date');
            } elseif (in_array($column, ['first_issue_on', 'last_issue_on'], true) && $value !== null && $value > $today
                && $value !== substr((string) ($old?->{$column} ?? ''), 0, 10)) {
                $errors[$column] = __('argo_clients.errors.issue_future');
            } elseif ($kind === 'email' && $value !== null && filter_var($value, FILTER_VALIDATE_EMAIL) === false) {
                $errors[$column] = __('argo_clients.errors.email');
            }
            $values[$column] = $value;
        }
        if ($old !== null) {
            unset($errors['followup_on']);
            $values['followup_on'] = isset($old->followup_on) ? substr((string) $old->followup_on, 0, 10) : null;
        }
        if ($values['name'] === null) {
            $errors['name'] = __('argo_clients.errors.name');
        }
        if (! isset($errors['first_issue_on']) && ! isset($errors['last_issue_on']) && $values['first_issue_on'] !== null && $values['last_issue_on'] !== null
            && $values['first_issue_on'] > $values['last_issue_on']) {
            $errors['last_issue_on'] = __('argo_clients.errors.issue_order');
        }
        $code = self::text($input['agency_code'] ?? null, false, 'agency_code');
        if ($code !== null && mb_strlen($code) > 100) {
            $errors['agency_code'] = __('argo_clients.errors.too_long', ['max' => 100]);
        }
        $values['agency_code'] = $code;
        $activity = self::text($input['activity_status'] ?? null, false, 'activity_status');
        if ($activity !== null && ! in_array($activity, self::ACTIVITY, true)) {
            $errors['activity_status'] = __('argo_clients.errors.option');
        }
        $values['activity_status'] = $activity;
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $values;
    }

    /** One option value of a single-field change (stage board, activity), with the same rule as a full save. */
    public static function option(string $column, mixed $value, object $old): ?string
    {
        $value = self::text($value, false, $column);
        $allowed = $column === 'activity_status' ? self::ACTIVITY : self::OPTIONS[$column];
        if ($column === 'stage' && $value === null) {
            $value = $old->stage;
        }
        if ($value !== null && ! in_array($value, $allowed, true) && $value !== $old->{$column}) {
            throw ValidationException::withMessages([$column => __('argo_clients.errors.option')]);
        }

        return $value;
    }

    /** Trimmed text without control characters (line breaks allowed in long text), or null when empty. */
    public static function text(mixed $value, bool $multiline, string $field = 'name'): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }
        $value = trim(str_replace("\r\n", "\n", (string) $value));
        if ($value === '') {
            return null;
        }
        if (preg_match($multiline ? '/[\x00-\x09\x0B-\x1F\x7F]/u' : '/[[:cntrl:]]/u', $value) === 1 || ! mb_check_encoding($value, 'UTF-8')) {
            throw ValidationException::withMessages([$field => __('argo_clients.errors.characters')]);
        }

        return $value;
    }

    public static function date(string $value): bool
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $part) !== 1) {
            return false;
        }

        return checkdate((int) $part[2], (int) $part[3], (int) $part[1]);
    }

    /** The label of a stored option in the current language; a custom value shows as stored, the legacy Completed stages translated. */
    public static function label(string $column, ?string $value): string
    {
        if ($value === null || $value === '') {
            return (string) $value;
        }
        $legacy = __('argo_clients.legacy_stages');
        if ($column === 'stage' && is_array($legacy) && isset($legacy[mb_strtolower(trim($value))])) {
            return (string) $legacy[mb_strtolower(trim($value))];
        }
        if (app()->getLocale() !== 'en') {
            return $value;
        }
        $labels = __('argo_clients.options.'.$column);

        return is_array($labels) && isset($labels[$value]) ? (string) $labels[$value] : $value;
    }
}
