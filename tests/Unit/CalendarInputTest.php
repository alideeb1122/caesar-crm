<?php

namespace Tests\Unit;

use App\Calendar\CalendarInput;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CalendarInputTest extends TestCase
{
    private function valid(array $overrides = []): array
    {
        return array_merge([
            'title' => '  Monthly   review ', 'location' => ' Erbil  office ', 'description' => null, 'url' => '',
            'label' => 'business', 'audience' => 'departments', 'department_ids' => ['9', 3, '3'], 'user_ids' => [],
            'all_day' => '0', 'starts_at' => '2026-11-01T01:30', 'ends_at' => '2026-11-01T03:00', 'start_date' => '', 'end_date' => null,
        ], $overrides);
    }

    private function errors(array $input): array
    {
        try {
            (new CalendarInput)->normalize($input);
        } catch (ValidationException $exception) {
            return $exception->errors();
        }
        $this->fail('Expected a validation error.');
    }

    public function test_timed_event_is_normalized_to_utc_across_the_previous_date(): void
    {
        $this->assertSame([
            'title' => 'Monthly review', 'location' => 'Erbil office', 'description' => null, 'url' => null,
            'label' => 'business', 'audience' => 'departments', 'department_ids' => [3, 9], 'user_ids' => [],
            'all_day' => false, 'start_date' => null, 'end_date' => null,
            'starts_at_utc' => '2026-10-31 22:30:00', 'ends_at_utc' => '2026-11-01 00:00:00',
        ], (new CalendarInput)->normalize($this->valid()));
    }

    #[DataProvider('allDayPeriods')]
    public function test_all_day_event_keeps_inclusive_local_dates(mixed $flag, string $start, string $end): void
    {
        $result = (new CalendarInput)->normalize($this->valid([
            'all_day' => $flag, 'start_date' => $start, 'end_date' => $end, 'starts_at' => null, 'ends_at' => '',
        ]));

        $this->assertSame([true, $start, $end, null, null],
            [$result['all_day'], $result['start_date'], $result['end_date'], $result['starts_at_utc'], $result['ends_at_utc']]);
    }

    public static function allDayPeriods(): array
    {
        return [
            'same day' => [true, '2026-11-01', '2026-11-01'],
            'leap day' => ['1', '2028-02-29', '2028-03-01'],
        ];
    }

    #[DataProvider('audiences')]
    public function test_only_the_list_of_the_chosen_audience_is_kept(string $audience, array $departments, array $users): void
    {
        $result = (new CalendarInput)->normalize($this->valid(['audience' => $audience, 'department_ids' => $departments, 'user_ids' => $users]));

        $this->assertSame([$departments, $users], [$result['department_ids'], $result['user_ids']]);
    }

    public static function audiences(): array
    {
        return [
            'company' => ['company', [], []],
            'users' => ['users', [], [4, 12]],
        ];
    }

    #[DataProvider('refusals')]
    public function test_invalid_values_are_refused_on_their_field(array $overrides, string $field, string $key): void
    {
        $errors = $this->errors($this->valid($overrides));

        $max = ['too_long' => 190, 'too_many' => 200, 'url' => 2048, 'description_too_long' => 10000][$key] ?? null;
        $this->assertSame([__('calendar.'.$key, ['max' => $max])], $errors[$field] ?? null, json_encode($errors, JSON_UNESCAPED_UNICODE));
    }

    public static function refusals(): array
    {
        return [
            'blank title' => [['title' => " \u{00A0} "], 'title', 'required'],
            'array title' => [['title' => ['x']], 'title', 'invalid'],
            'title too long' => [['title' => str_repeat('ب', 191)], 'title', 'too_long'],
            'title bidi override' => [['title' => "Meet\u{202E}"], 'title', 'invalid'],
            'location newline' => [['location' => "Erbil\nDuhok"], 'location', 'invalid'],
            'location invalid utf8' => [['location' => "Erbil\xC3"], 'location', 'invalid'],
            'description control' => [['description' => "agenda\x07"], 'description', 'invalid'],
            'description null byte' => [['description' => "agenda\x00"], 'description', 'invalid'],
            'description bidi isolate' => [['description' => "agenda\u{2066}"], 'description', 'invalid'],
            'description too large' => [['description' => str_repeat('ب', 5000).'a'], 'description', 'description_too_long'],
            'http url' => [['url' => 'http://example.com'], 'url', 'url'],
            'javascript url' => [['url' => 'javascript:alert(1)'], 'url', 'url'],
            'relative url' => [['url' => '//example.com/a'], 'url', 'url'],
            'url without slashes' => [['url' => 'https:example.com'], 'url', 'url'],
            'url userinfo' => [['url' => 'https://user:pass@example.com/'], 'url', 'url'],
            'url backslash host' => [['url' => 'https://example.com\\@evil.test'], 'url', 'url'],
            'url inner space' => [['url' => 'https://example.com/a b'], 'url', 'url'],
            'url outer space' => [['url' => ' https://example.com'], 'url', 'url'],
            'url tab' => [['url' => "https://example.com/\t"], 'url', 'url'],
            'url non-ascii' => [['url' => 'https://example.com/بحث'], 'url', 'url'],
            'url port overflow' => [['url' => 'https://example.com:65536/'], 'url', 'url'],
            'malformed ipv6 host' => [['url' => 'https://[::::]/'], 'url', 'url'],
            'url too long' => [['url' => 'https://example.com/'.str_repeat('a', 2029)], 'url', 'url'],
            'missing label' => [['label' => null], 'label', 'required'],
            'label by case' => [['label' => 'Business'], 'label', 'invalid'],
            'missing audience' => [['audience' => ''], 'audience', 'required'],
            'unknown audience' => [['audience' => 'everyone'], 'audience', 'invalid'],
            'departments without list' => [['department_ids' => []], 'department_ids', 'required'],
            'irrelevant user list' => [['user_ids' => ['4']], 'user_ids', 'not_allowed'],
            'company with departments' => [['audience' => 'company'], 'department_ids', 'not_allowed'],
            'users without list' => [['audience' => 'users', 'department_ids' => []], 'user_ids', 'required'],
            'zero id' => [['department_ids' => ['0']], 'department_ids', 'invalid'],
            'padded id' => [['department_ids' => ['07']], 'department_ids', 'invalid'],
            'float id' => [['department_ids' => [3.0]], 'department_ids', 'invalid'],
            'id overflow' => [['department_ids' => ['9223372036854775808']], 'department_ids', 'invalid'],
            'nested id' => [['department_ids' => [['3']]], 'department_ids', 'invalid'],
            'scalar list' => [['department_ids' => '3'], 'department_ids', 'invalid'],
            'keyed list' => [['department_ids' => ['a' => '3']], 'department_ids', 'invalid'],
            'too many ids' => [['department_ids' => range(1, 201)], 'department_ids', 'too_many'],
            'missing all_day' => [['all_day' => null], 'all_day', 'required'],
            'integer all_day' => [['all_day' => 1], 'all_day', 'invalid'],
            'word all_day' => [['all_day' => 'true'], 'all_day', 'invalid'],
            'timed with a date' => [['start_date' => '2026-11-01'], 'start_date', 'not_allowed'],
            'all day with a time' => [['all_day' => true, 'start_date' => '2026-11-01', 'end_date' => '2026-11-01'], 'starts_at', 'not_allowed'],
            'missing start time' => [['starts_at' => ''], 'starts_at', 'required'],
            'seconds' => [['starts_at' => '2026-11-01T01:30:00'], 'starts_at', 'datetime'],
            'space separator' => [['ends_at' => '2026-11-01 03:00'], 'ends_at', 'datetime'],
            'impossible hour' => [['ends_at' => '2026-11-01T24:00'], 'ends_at', 'datetime'],
            'historical spring gap' => [['starts_at' => '2021-03-26T00:30'], 'starts_at', 'datetime'],
            'UTC below database range' => [['starts_at' => '1000-01-01T00:00'], 'starts_at', 'datetime'],
            'equal times' => [['ends_at' => '2026-11-01T01:30'], 'ends_at', 'time_order'],
            'end before start' => [['ends_at' => '2026-11-01T01:29'], 'ends_at', 'time_order'],
            'missing end date' => [['all_day' => '1', 'starts_at' => null, 'ends_at' => null, 'start_date' => '2026-11-01'], 'end_date', 'required'],
            'non-leap day' => [['all_day' => '1', 'starts_at' => null, 'ends_at' => null, 'start_date' => '2027-02-29', 'end_date' => '2027-03-01'], 'start_date', 'date'],
            'year below range' => [['all_day' => '1', 'starts_at' => null, 'ends_at' => null, 'start_date' => '0999-12-31', 'end_date' => '2026-01-01'], 'start_date', 'date'],
            'date with null byte' => [['all_day' => '1', 'starts_at' => null, 'ends_at' => null, 'start_date' => "2026-11-01\x00", 'end_date' => '2026-11-01'], 'start_date', 'date'],
            'array date' => [['all_day' => '1', 'starts_at' => null, 'ends_at' => null, 'start_date' => ['2026-11-01'], 'end_date' => '2026-11-01'], 'start_date', 'date'],
            'end date before start' => [['all_day' => '1', 'starts_at' => null, 'ends_at' => null, 'start_date' => '2026-11-02', 'end_date' => '2026-11-01'], 'end_date', 'date_order'],
        ];
    }

    #[DataProvider('forgedFields')]
    public function test_server_owned_and_unsupported_fields_are_refused(string $field): void
    {
        $this->assertSame([__('calendar.unknown_field')], $this->errors($this->valid([$field => '1']))[$field]);
    }

    public static function forgedFields(): array
    {
        return array_map(fn (string $field): array => [$field], [
            'creator_user_id' => 'creator_user_id', 'version' => 'version', 'status' => 'status', 'starts_at_utc' => 'starts_at_utc',
            'participant_ids' => 'participant_ids', 'guest_emails' => 'guest_emails', 'recurrence' => 'recurrence', 'notify' => 'notify',
            'affects_attendance' => 'affects_attendance',
        ]);
    }

    public function test_optional_text_is_cleaned_and_bounded(): void
    {
        $result = (new CalendarInput)->normalize($this->valid([
            'location' => '  ', 'url' => 'https://Meet.Example.com:8443/room/7?id=a%20b&x=@y#top',
            'description' => "\r\n  Agenda:\r\n\t1. review\u{200C}\rend  \n",
        ]));
        $this->assertSame([null, 'https://Meet.Example.com:8443/room/7?id=a%20b&x=@y#top', "Agenda:\n\t1. review\u{200C}\nend"],
            [$result['location'], $result['url'], $result['description']]);

        $bounded = (new CalendarInput)->normalize($this->valid([
            'title' => str_repeat('ب', 190), 'description' => str_repeat('ب', 5000), 'url' => 'https://example.com/'.str_repeat('a', 2028),
        ]));
        $this->assertSame([190, 10000, 2048], [mb_strlen($bounded['title']), strlen($bounded['description']), strlen($bounded['url'])]);
    }

    public function test_all_field_errors_are_reported_together_in_arabic_and_english(): void
    {
        foreach (['ar' => 'هذا الحقل مطلوب.', 'en' => 'This field is required.'] as $locale => $required) {
            app()->setLocale($locale);
            $errors = $this->errors([]);
            // Without an audience or an all_day flag neither the lists nor the period can be judged yet.
            $this->assertSame(['audience', 'title', 'label', 'all_day'], array_keys($errors));
            $this->assertSame([$required], $errors['title']);
        }
    }
}
