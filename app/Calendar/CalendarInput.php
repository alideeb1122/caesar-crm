<?php

namespace App\Calendar;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Validation\ValidationException;

/**
 * Pure normalization of the shared calendar event fields (D-264, S-12-CAL1). No database: whether the departments or users
 * exist, and whether the actor may publish to them, belong to the locked command. Creator, version, status and every
 * notification, attendance or recurrence field are never accepted. Meet guests grant no CRM access.
 * Text bounds are checked on the cleaned value; nothing is truncated. The URL is checked as text and never requested.
 */
final class CalendarInput
{
    /** Event times are entered and read in Damascus time, as everywhere else in the CRM. */
    public const TIMEZONE = 'Asia/Damascus';

    /** 'meeting' (CAL-GOOGLE-MEET) gets a generated Google Meet link while Google Meet is configured. */
    public const LABELS = ['business', 'administrative', 'occasion', 'other', 'meeting'];

    public const AUDIENCES = ['company', 'departments', 'users'];

    /** The audience list each audience requires; every other list must stay empty. */
    public const AUDIENCE_LISTS = ['company' => null, 'departments' => 'department_ids', 'users' => 'user_ids'];

    /** VARCHAR(190) title and location, in characters. */
    public const LINE_MAX = 190;

    public const DESCRIPTION_MAX_BYTES = 10000;

    public const URL_MAX = 2048;

    public const IDS_MAX = 200;

    public const FIELDS = [
        'title', 'location', 'description', 'url', 'label', 'audience', 'department_ids', 'user_ids',
        'all_day', 'start_date', 'end_date', 'starts_at', 'ends_at', 'invite_external', 'external_emails',
    ];

    /** Joiners are valid in names; unlike bidi overrides, they must not be rejected with other format controls. */
    private const UNSAFE = '/(?![\x{200C}\x{200D}])[\p{Cc}\p{Cf}\p{Co}\p{Cn}\p{Zl}\p{Zp}\x{034F}\x{115F}\x{1160}\x{3164}\x{FFA0}\x{FE00}-\x{FE0F}\x{E0100}-\x{E01EF}]/u';

    /** The description may also keep its tabs and line breaks. */
    private const UNSAFE_MULTILINE = '/(?![\x{200C}\x{200D}\t\n\r])[\p{Cc}\p{Cf}\p{Co}\p{Cn}\p{Zl}\p{Zp}\x{034F}\x{115F}\x{1160}\x{3164}\x{FFA0}\x{FE00}-\x{FE0F}\x{E0100}-\x{E01EF}]/u';

    /** https://host[:port] then an optional path, query or fragment; no userinfo, backslash, space or non-ASCII byte. */
    private const URL = '~\Ahttps://(?:[A-Za-z0-9](?:[A-Za-z0-9-]*[A-Za-z0-9])?(?:\.[A-Za-z0-9](?:[A-Za-z0-9-]*[A-Za-z0-9])?)*|\[[0-9A-Fa-f:.]+\])(?::([0-9]{1,5}))?(?:[/?#][\x21-\x5B\x5D-\x7E]*)?\z~i';

    /**
     * @return array{title: string, location: ?string, description: ?string, url: ?string, label: string, audience: string,
     *               department_ids: list<int>, user_ids: list<int>, all_day: bool, start_date: ?string, end_date: ?string,
     *               starts_at_utc: ?string, ends_at_utc: ?string} all-day dates as Y-m-d, timed instants as UTC Y-m-d H:i:s
     */
    public function normalize(array $input): array
    {
        $errors = [];
        foreach (array_keys($input) as $key) {
            if (! in_array($key, self::FIELDS, true)) {
                $errors[(string) $key][] = __('calendar.unknown_field');
            }
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        $audience = $this->choice($input, 'audience', self::AUDIENCES, $errors);
        $values = [
            'title' => $this->line($input, 'title', true, $errors),
            'location' => $this->line($input, 'location', false, $errors),
            'description' => $this->description($input, $errors),
            'url' => $this->url($input, $errors),
            'label' => $this->choice($input, 'label', self::LABELS, $errors),
            'audience' => $audience,
            'department_ids' => $this->ids($input, 'department_ids', $audience, $errors),
            'user_ids' => $this->ids($input, 'user_ids', $audience, $errors),
        ] + $this->period($input, $errors);

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        if (isset($input['invite_external']) || isset($input['external_emails'])) {
            $enabled = $input['invite_external'] ?? '0';
            $raw = $input['external_emails'] ?? '';
            if (! is_string($raw) || strlen($raw) > 6000 || ! in_array($enabled, ['0', '1'], true)
                || ($enabled === '1' && $values['label'] !== 'meeting') || ($enabled === '0' && trim($raw) !== '')) {
                throw ValidationException::withMessages(['external_emails' => __('google_meet.invalid_guests')]);
            }
            if ($values['label'] === 'meeting') {
                $emails = $enabled === '1' ? array_unique(preg_split('/[ ,;،؛\r\n\t]+/u', strtolower(trim($raw)), -1, PREG_SPLIT_NO_EMPTY) ?: []) : [];
                if (($enabled === '1' && ! $emails) || count($emails) > 20) {
                    throw ValidationException::withMessages(['external_emails' => __('google_meet.invalid_guests')]);
                }
                foreach ($emails as $email) {
                    if (strlen($email) > 254 || ! filter_var($email, FILTER_VALIDATE_EMAIL) || str_contains($email, '"')) {
                        throw ValidationException::withMessages(['external_emails' => __('google_meet.invalid_guests')]);
                    }
                }
                sort($emails);
                $values['external_guests'] = $emails;
            }
        }

        return $values;
    }

    private function absent(mixed $value): bool
    {
        return $value === null || $value === '';
    }

    private function choice(array $input, string $field, array $allowed, array &$errors): ?string
    {
        $value = $input[$field] ?? null;
        if ($this->absent($value)) {
            $errors[$field][] = __('calendar.required');

            return null;
        }
        if (! is_string($value) || ! in_array($value, $allowed, true)) {
            $errors[$field][] = __('calendar.invalid');

            return null;
        }

        return $value;
    }

    /** One-line text: safe UTF-8, trimmed, collapsed spaces, case kept as entered, at most LINE_MAX characters. */
    private function line(array $input, string $field, bool $required, array &$errors): ?string
    {
        $value = $input[$field] ?? null;
        if ($value !== null && (! is_string($value) || ! mb_check_encoding($value, 'UTF-8') || preg_match(self::UNSAFE, $value) !== 0)) {
            $errors[$field][] = __('calendar.invalid');

            return null;
        }
        $clean = $value === null ? '' : trim(preg_replace('/[ \p{Zs}]+/u', ' ', $value), ' ');
        if ($clean === '') {
            if ($required) {
                $errors[$field][] = __('calendar.required');
            }

            return null;
        }
        if (mb_strlen($clean, 'UTF-8') > self::LINE_MAX) {
            $errors[$field][] = __('calendar.too_long', ['max' => self::LINE_MAX]);

            return null;
        }

        return $clean;
    }

    /** Optional multi-line text kept as entered except for \n line endings and blank edges, bounded in UTF-8 bytes. */
    private function description(array $input, array &$errors): ?string
    {
        $value = $input['description'] ?? null;
        if ($value !== null && (! is_string($value) || ! mb_check_encoding($value, 'UTF-8') || preg_match(self::UNSAFE_MULTILINE, $value) !== 0)) {
            $errors['description'][] = __('calendar.invalid');

            return null;
        }
        $clean = trim(preg_replace('/\r\n|\r/', "\n", $value ?? ''), " \t\n");
        if (strlen($clean) > self::DESCRIPTION_MAX_BYTES) {
            $errors['description'][] = __('calendar.description_too_long', ['max' => self::DESCRIPTION_MAX_BYTES]);

            return null;
        }

        return $clean === '' ? null : $clean;
    }

    /** Optional absolute HTTPS link, stored exactly as entered; it is only ever shown, never fetched or redirected to. */
    private function url(array $input, array &$errors): ?string
    {
        $value = $input['url'] ?? null;
        if ($this->absent($value)) {
            return null;
        }
        if (! is_string($value) || strlen($value) > self::URL_MAX || filter_var($value, FILTER_VALIDATE_URL) === false || preg_match(self::URL, $value, $match) !== 1
            || (isset($match[1]) && $match[1] !== '' && (int) $match[1] > 65535)) {
            $errors['url'][] = __('calendar.url', ['max' => self::URL_MAX]);

            return null;
        }

        return $value;
    }

    /**
     * Canonical positive IDs, sorted and deduplicated. Only the list the audience requires may be non-empty; without a valid
     * audience only the list shape is judged. Whether the rows exist is checked by the command.
     *
     * @return list<int>
     */
    private function ids(array $input, string $field, ?string $audience, array &$errors): array
    {
        $value = $input[$field] ?? null;
        if ($this->absent($value)) {
            $value = [];
        }
        if (! is_array($value) || ! array_is_list($value)) {
            $errors[$field][] = __('calendar.invalid');

            return [];
        }
        $ids = [];
        $max = (string) PHP_INT_MAX;
        foreach ($value as $id) {
            if (is_int($id) && $id > 0) {
                $ids[$id] = $id;

                continue;
            }
            if (! is_string($id) || preg_match('/\A[1-9][0-9]{0,18}\z/', $id) !== 1 || (strlen($id) === strlen($max) && strcmp($id, $max) > 0)) {
                $errors[$field][] = __('calendar.invalid');

                return [];
            }
            $ids[(int) $id] = (int) $id;
        }
        ksort($ids);
        $ids = array_values($ids);
        if (count($ids) > self::IDS_MAX) {
            $errors[$field][] = __('calendar.too_many', ['max' => self::IDS_MAX]);

            return [];
        }
        if ($audience !== null) {
            $required = self::AUDIENCE_LISTS[$audience] === $field;
            if ($required && $ids === []) {
                $errors[$field][] = __('calendar.required');
            } elseif (! $required && $ids !== []) {
                $errors[$field][] = __('calendar.not_allowed');
            }
        }

        return $ids;
    }

    /**
     * All-day events keep inclusive local dates; timed events convert Damascus local times to UTC. The fields of the other
     * mode must be absent or blank. Without a valid all_day flag neither mode is judged.
     *
     * @return array{all_day: ?bool, start_date: ?string, end_date: ?string, starts_at_utc: ?string, ends_at_utc: ?string}
     */
    private function period(array $input, array &$errors): array
    {
        $period = ['all_day' => null, 'start_date' => null, 'end_date' => null, 'starts_at_utc' => null, 'ends_at_utc' => null];
        $flag = $input['all_day'] ?? null;
        if ($this->absent($flag)) {
            $errors['all_day'][] = __('calendar.required');

            return $period;
        }
        if (! in_array($flag, [true, false, '1', '0'], true)) {
            $errors['all_day'][] = __('calendar.invalid');

            return $period;
        }
        $period['all_day'] = $flag === true || $flag === '1';
        [$used, $unused] = $period['all_day'] ? [['start_date', 'end_date'], ['starts_at', 'ends_at']] : [['starts_at', 'ends_at'], ['start_date', 'end_date']];
        foreach ($unused as $field) {
            if (! $this->absent($input[$field] ?? null)) {
                $errors[$field][] = __('calendar.not_allowed');
            }
        }
        if ($period['all_day']) {
            $start = $this->date($input, 'start_date', $errors);
            $end = $this->date($input, 'end_date', $errors);
            if ($start !== null && $end !== null && $end < $start) {
                $errors['end_date'][] = __('calendar.date_order');
            }

            return array_replace($period, ['start_date' => $start, 'end_date' => $end]);
        }
        $start = $this->instant($input, $used[0], $errors);
        $end = $this->instant($input, $used[1], $errors);
        if ($start !== null && $end !== null && $end <= $start) {
            $errors['ends_at'][] = __('calendar.time_order');
        }

        return array_replace($period, ['starts_at_utc' => $start, 'ends_at_utc' => $end]);
    }

    /** Strict YYYY-MM-DD in years 1000..9999; the round trip refuses rolled-over dates. */
    private function date(array $input, string $field, array &$errors): ?string
    {
        $value = $input[$field] ?? null;
        if ($this->absent($value)) {
            $errors[$field][] = __('calendar.required');

            return null;
        }
        $date = is_string($value) && preg_match('/\A[1-9][0-9]{3}-[0-9]{2}-[0-9]{2}\z/', $value) === 1
            ? DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone(self::TIMEZONE))
            : false;
        if ($date === false || $date->format('Y-m-d') !== $value) {
            $errors[$field][] = __('calendar.date');

            return null;
        }

        return $value;
    }

    /**
     * Strict Damascus YYYY-MM-DDTHH:MM; the round trip refuses rolled-over or nonexistent local times, and the UTC instant
     * must stay within years 1000..9999. No past/future or duration rule.
     */
    private function instant(array $input, string $field, array &$errors): ?string
    {
        $value = $input[$field] ?? null;
        if ($this->absent($value)) {
            $errors[$field][] = __('calendar.required');

            return null;
        }
        $local = is_string($value) && preg_match('/\A[1-9][0-9]{3}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}\z/', $value) === 1
            ? DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $value, new DateTimeZone(self::TIMEZONE))
            : false;
        $utc = $local === false ? null : $local->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        if ($local === false || $local->format('Y-m-d\TH:i') !== $value || $utc < '1000-01-01 00:00:00') {
            $errors[$field][] = __('calendar.datetime');

            return null;
        }

        return $utc;
    }
}
