<?php

namespace Tests\Feature;

use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use OpenSpout\Reader\XLSX\Reader;
use RuntimeException;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\Stream\AbstractStream;
use Tests\Support\AttendanceTestCase;

/**
 * HR-WORKSPACE over real routes, logins, CSRF and MariaDB with synthetic accounts. At 10:00 Damascus on 2026-11-01: a
 * night shift opened 23:00 the evening before is still on duty under its own department, one employee came and left, and
 * another is open. HR's home shows exactly that from one read; nobody else's home shows company attendance. "Send today's
 * summary" freezes that instant, downloads it, mails it once to the Owner's verified address through a scripted SMTP server
 * (no network, no real mail), replays instead of resending, records refusals, and the Owner's archive lists and serves
 * every snapshot, read-only.
 */
class HrWorkspaceHttpTest extends AttendanceTestCase
{
    private HrSummarySmtpStream $smtp;

    private EsmtpTransport $transport;

    private ?string $httpUser = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertTrue(Route::has('staff.attendance-summaries.store'));
        config()->set('mail.default', 'smtp');
        config()->set('mail.mailers.smtp', ['transport' => 'smtp', 'host' => '127.0.0.1', 'port' => 2525, 'timeout' => 30]);
        config()->set('mail.from', ['address' => 'crm-sender@example.test', 'name' => 'Caesar CRM']);
        $this->smtp = new HrSummarySmtpStream;
        $this->smtp->setTimeout(30);
        $this->transport = new EsmtpTransport('127.0.0.1', 2525, false, null, null, $this->smtp);
        Mail::mailer('smtp')->setSymfonyTransport($this->transport);
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            while ($this->database->transactionLevel() > 0) {
                $this->database->rollBack();
            }
            $this->database->table('report_copies')->delete();
            $this->database->table('report_recipients')->delete();
            $this->database->table('attendance_day_summaries')->delete();
        }
        if (isset($this->transport)) {
            $this->transport->stop();
        }
        parent::tearDown();
    }

    /** The day described above; HR is signed in over HTTP at 10:00. */
    private function day(): array
    {
        $this->recorder();
        $this->database->table('departments')->where('id', $this->actors['staff']['department'])->update(['name_ar' => 'ظ‚ط³ظ… ط§ظ„ظپظٹط²ط§ ط§ظ„ط§طµط·ظ†ط§ط¹ظٹ', 'name_en' => 'Synthetic Visa']);
        $night = $this->department('OPS');
        $this->database->table('departments')->where('id', $night)->update(['name_ar' => 'ظ‚ط³ظ… ط§ظ„طھط´ط؛ظٹظ„ ط§ظ„ظ„ظٹظ„ظٹ', 'name_en' => 'Night Operations']);
        $this->member('night', 'employee', $night);
        $this->member('late', 'employee', $this->actors['staff']['department']);
        $this->member('hr', 'hr', $this->department('HR'));
        foreach (['staff' => 'ظ…ظˆط¸ظپ ط§ظ„طµط¨ط§ط­', 'night' => 'ط¹ط§ظ…ظ„ ط§ظ„ظ„ظٹظ„', 'late' => 'ظ…ظˆط¸ظپط© ظ…طھط£ط®ط±ط©', 'hr' => 'ظ…ظˆط¸ظپط© ط§ظ„ظ…ظˆط§ط±ط¯'] as $actor => $name) {
            $this->database->table('users')->where('id', $this->actors[$actor]['id'])->update(['display_name_ar' => $name, 'display_name_en' => $name.' EN']);
        }
        $this->moveTo('2026-10-31 23:00:00');
        $night = $this->clockIn('regular', 'night');
        $this->moveTo('2026-11-01 08:00:00');
        $morning = $this->clockIn();
        $this->moveTo('2026-11-01 09:00:00');
        $this->clockOut($morning);
        $this->moveTo('2026-11-01 09:30:00');
        $late = $this->clockIn('regular', 'late');
        $this->moveTo('2026-11-01 10:00:00');
        $this->http('hr');

        return ['night' => $night, 'late' => $late];
    }

    public function test_hr_home_shows_who_is_on_duty_and_today_from_one_read_and_nobody_else_sees_it(): void
    {
        $this->day();
        $home = $this->httpRequest('/staff?lang=ar')->assertOk()->assertSee('data-hr-today', false)->assertDontSee('alert alert-info', false)
            ->assertSee(__('hr_workspace.home.captured', ['date' => '2026-11-01', 'time' => '10:00'], 'ar'));
        $html = $home->getContent();
        $this->assertLessThan(strpos($html, 'data-complaints-summary'), strpos($html, 'data-hr-today'));
        // On duty: the cross-midnight shift under its own department, and the late arrival; not the one who left.
        foreach (['night', 'late'] as $actor) {
            $this->assertStringContainsString('data-hr-on-duty-user="'.$this->actors[$actor]['id'].'"', $html, $actor);
        }
        $this->assertStringNotContainsString('data-hr-on-duty-user="'.$this->actors['staff']['id'].'"', $html);
        $home->assertSee('ظ‚ط³ظ… ط§ظ„طھط´ط؛ظٹظ„ ط§ظ„ظ„ظٹظ„ظٹ')->assertSee('2026-10-31 23:00')->assertSee(__('hr_workspace.home.earlier_day', [], 'ar'));
        $this->assertStringContainsString('data-hr-count="on_duty">2<', $html);
        $this->assertStringContainsString('data-hr-count="people_today">2<', $html, 'The night shift belongs to yesterday\'s work date.');
        $this->assertStringContainsString('data-hr-count="open_today">1<', $html);
        $this->assertStringContainsString('data-hr-count="closed_today">1<', $html);
        $this->assertSame(1, substr_count($html, 'data-hr-session-state="closed"'));
        $this->assertSame(1, substr_count($html, 'data-hr-shift-open'));
        $home->assertSee('<span dir="ltr">09:00</span>', false);

        // Ordinary employees never receive the company list or the action, and are refused the command.
        foreach (['late', 'staff'] as $actor) {
            $this->http($actor);
            $page = $this->httpRequest('/staff?lang=ar')->assertOk()->assertDontSee('data-hr-today', false)->assertDontSee('ط¹ط§ظ…ظ„ ط§ظ„ظ„ظٹظ„')
                ->assertDontSee(route('staff.attendance-summaries.store'), false);
            $this->assertStringNotContainsString('ظ‚ط³ظ… ط§ظ„طھط´ط؛ظٹظ„ ط§ظ„ظ„ظٹظ„ظٹ', $page->getContent());
            $this->httpRequest('/staff/attendance/day-summaries', ['lang' => 'ar', 'idempotency_key' => bin2hex(random_bytes(16))])->assertForbidden();
        }
        $this->assertSame(0, $this->database->table('attendance_day_summaries')->count());
        $this->assertSame([], $this->smtp->accepted);
    }

    public function test_send_freezes_the_instant_mails_the_owner_once_and_replays_a_resubmission(): void
    {
        $started = $this->day();
        $key = $this->formKey();
        $response = $this->httpRequest('/staff/attendance/day-summaries', ['lang' => 'ar', 'idempotency_key' => $key]);
        $response->assertStatus(303)->assertRedirect(route('staff.home', ['lang' => 'ar']).'#hr-today');
        $summary = $this->database->table('attendance_day_summaries')->sole();
        $owner = $this->database->table('users')->where('account_code', $this->credentials['account_code'])->sole();
        $this->assertSame(['delivered', (int) $owner->id, $this->actors['hr']['id'], '2026-11-01', 2, 2, null],
            [$summary->delivery_state, (int) $summary->recipient_user_id, (int) $summary->requested_by_user_id, $summary->work_date,
                (int) $summary->on_duty_count, (int) $summary->people_count, $summary->delivery_error]);
        $this->assertSame($this->utc('2026-11-01 10:00:00'), $summary->captured_at);
        $this->assertSame(hash('sha256', $summary->payload_json), $summary->payload_sha256);
        // One message, to the Owner's verified address only, with the file attached.
        $this->assertCount(1, $this->smtp->accepted);
        [$recipient, $message] = $this->smtp->accepted[0];
        $this->assertSame($owner->recovery_email, $recipient);
        $this->assertStringContainsString('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', $message);
        $this->assertStringContainsString('Content-Disposition: attachment', $message);

        $home = $this->httpRequest('/staff?lang=ar')->assertOk()->assertSee('data-summary-result="delivered"', false)->assertSee('data-auto-download', false);
        $download = route('staff.attendance-summaries.download', ['id' => $summary->id, 'lang' => 'ar']);
        $home->assertSee(e($download), false);
        $this->httpRequest('/staff?lang=ar')->assertOk()->assertDontSee('data-auto-download', false)->assertSee('data-hr-summary-state="delivered"', false);

        // The same form again (a double click or a browser retry): the same row, no second message.
        $this->httpRequest('/staff/attendance/day-summaries', ['lang' => 'ar', 'idempotency_key' => $key])->assertStatus(303);
        $this->assertSame(1, $this->database->table('attendance_day_summaries')->count());
        $this->assertCount(1, $this->smtp->accepted);
        $this->httpRequest('/staff?lang=ar')->assertSee(__('hr_workspace.summary.replayed', [], 'ar'));

        // Later facts never change the snapshot: the late employee leaves, the file still says the shift is open.
        $this->moveTo('2026-11-01 11:00:00');
        $this->clockOut($started['late'], 'late');
        // Moving the clock ends every login's idle window; the browser signs in again.
        $this->httpUser = null;
        $this->http('hr');
        $sheets = $this->sheets($this->httpRequest($download)->assertOk()->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'));
        $today = array_values($sheets)[2];
        $open = array_values(array_filter($today, fn (array $row): bool => ($row[1] ?? null) === 'ظ…ظˆط¸ظپط© ظ…طھط£ط®ط±ط©'));
        $this->assertSame('ط§ظ„ط¯ظˆط§ظ… ظ…ظپطھظˆط­', $open[0][5], 'No invented checkout.');
        $this->assertSame('2026-11-01 09:00', array_values(array_filter($today, fn (array $row): bool => ($row[1] ?? null) === 'ظ…ظˆط¸ظپ ط§ظ„طµط¨ط§ط­'))[0][5]);
        $this->assertSame('ط¹ط§ظ…ظ„ ط§ظ„ظ„ظٹظ„', array_values($sheets)[1][1][1]);

        // A deliberate new snapshot (a new page, a new key) is a new row and a new message, taken at its own instant.
        $this->httpRequest('/staff/attendance/day-summaries', ['lang' => 'ar', 'idempotency_key' => $this->formKey()])->assertStatus(303);
        $this->assertSame(2, $this->database->table('attendance_day_summaries')->count());
        $this->assertCount(2, $this->smtp->accepted);
        $this->assertSame(1, (int) $this->database->table('attendance_day_summaries')->orderByDesc('id')->value('on_duty_count'));
    }

    public function test_a_refused_or_impossible_mail_is_recorded_and_the_snapshot_is_kept(): void
    {
        $this->day();
        $this->smtp->replies['.'] = "554 5.7.1 rejected\r\n";
        $this->httpRequest('/staff/attendance/day-summaries', ['lang' => 'ar', 'idempotency_key' => $this->formKey()])->assertStatus(303);
        $this->assertSame(['failed', 'smtp_rejected'], array_values((array) $this->database->table('attendance_day_summaries')->first(['delivery_state', 'delivery_error'])));
        $this->httpRequest('/staff?lang=ar')->assertSee('data-summary-result="failed"', false)->assertSee('data-summary-error-code="smtp_rejected"', false);

        // Without a single verified director address nothing is sent at all.
        unset($this->smtp->replies['.']);
        $this->database->table('users')->where('account_code', $this->credentials['account_code'])->update(['recovery_email_verified_at' => null]);
        $this->httpRequest('/staff/attendance/day-summaries', ['lang' => 'ar', 'idempotency_key' => $this->formKey()])->assertStatus(303);
        $this->assertSame(['failed', 'recipient_unavailable', null], array_values((array) $this->database->table('attendance_day_summaries')->orderByDesc('id')
            ->first(['delivery_state', 'delivery_error', 'recipient_user_id'])));
        $this->assertSame([], $this->smtp->accepted);
        $this->database->table('users')->where('account_code', $this->credentials['account_code'])->update(['recovery_email_verified_at' => DB::raw('UTC_TIMESTAMP(6)')]);

        // Mail switched off on the server: refused before any connection, and said so.
        config()->set('mail.default', 'log');
        $this->httpRequest('/staff/attendance/day-summaries', ['lang' => 'ar', 'idempotency_key' => $this->formKey()])->assertStatus(303);
        $this->assertSame('transport_unavailable', $this->database->table('attendance_day_summaries')->orderByDesc('id')->value('delivery_error'));
        $this->assertSame(3, $this->database->table('attendance_day_summaries')->count());
    }

    public function test_only_failed_copies_are_retried_and_copies_wait_for_a_verified_owner(): void
    {
        $this->day();
        $this->database->table('report_recipients')->insert(['email_address' => 'copy@copies.test', 'status' => 'active', 'created_by_user_id' => $this->actors['staff']['id'],
            'updated_by_user_id' => $this->actors['staff']['id'], 'created_at' => $this->utc('2026-11-01 09:00:00'), 'updated_at' => $this->utc('2026-11-01 09:00:00')]);
        $this->smtp->replies['.'] = "554 5.7.1 rejected\r\n";
        $this->httpRequest('/staff/attendance/day-summaries', ['lang' => 'ar', 'idempotency_key' => $this->formKey()])->assertStatus(303);
        $id = (int) $this->database->table('attendance_day_summaries')->sole()->id;
        $this->assertSame('failed', $this->database->table('report_copies')->where('day_summary_id', $id)->sole()->delivery_state);
        $this->httpRequest('/staff?lang=ar')->assertSee('data-hr-summary-retry', false)->assertSee('data-report-copies="0/1"', false)->assertDontSee('copy@copies.test');

        unset($this->smtp->replies['.']);
        $retry = '/staff/attendance/day-summaries/'.$id.'/retry';
        $this->http('late');
        $this->httpRequest($retry, ['lang' => 'ar'])->assertForbidden();
        $this->assertSame([], $this->smtp->accepted);
        $this->http('hr');
        $this->httpRequest($retry, ['lang' => 'ar'])->assertStatus(303);
        $this->assertSame(['copy@copies.test'], array_column($this->smtp->accepted, 0));
        $this->httpRequest('/staff?lang=ar')->assertSee('data-summary-result="failed"', false)->assertDontSee('data-hr-summary-retry', false)->assertDontSee('data-auto-download', false);
        $this->httpRequest($retry, ['lang' => 'ar'])->assertStatus(303);
        $this->httpRequest('/staff?lang=ar')->assertSee(__('hr_workspace.summary.not_retryable', [], 'ar'));
        $this->assertCount(1, $this->smtp->accepted);

        // The verified Owner stays mandatory: without one, no additional recipient receives the report either.
        $this->database->table('users')->where('account_code', $this->credentials['account_code'])->update(['recovery_email_verified_at' => null]);
        $this->httpRequest('/staff/attendance/day-summaries', ['lang' => 'ar', 'idempotency_key' => $this->formKey()])->assertStatus(303);
        $this->assertSame('pending', $this->database->table('report_copies')->orderByDesc('id')->value('delivery_state'));
        $this->assertCount(1, $this->smtp->accepted);
        $this->database->table('users')->where('account_code', $this->credentials['account_code'])->update(['recovery_email_verified_at' => DB::raw('UTC_TIMESTAMP(6)')]);
    }

    public function test_the_owner_archive_lists_and_serves_every_snapshot_read_only(): void
    {
        $this->day();
        $this->httpRequest('/staff/attendance/day-summaries', ['lang' => 'ar', 'idempotency_key' => $this->formKey()])->assertStatus(303);
        $this->smtp->replies['.'] = "554 rejected\r\n";
        $this->httpRequest('/staff/attendance/day-summaries', ['lang' => 'ar', 'idempotency_key' => $this->formKey()])->assertStatus(303);
        [$failed, $delivered] = $this->database->table('attendance_day_summaries')->orderByDesc('id')->pluck('id')->all();
        $staffKey = $this->formKey();

        $this->http('owner');
        $this->httpRequest('/owner/hr/summaries?lang=ar')->assertOk()->assertSee('data-owner-summary="'.$failed.'"', false)
            ->assertSee('data-owner-summary-state="failed"', false)->assertSee('data-owner-summary-state="delivered"', false)->assertSee('ظ…ظˆط¸ظپط© ط§ظ„ظ…ظˆط§ط±ط¯');
        $sheets = $this->sheets($this->httpRequest('/owner/hr/summaries/'.$delivered.'/download?lang=en')->assertOk());
        $this->assertSame('Shift open', array_values(array_filter(array_values($sheets)[2], fn (array $row): bool => ($row[1] ?? null) === 'ظ…ظˆط¸ظپط© ظ…طھط£ط®ط±ط© EN'))[0][5]);
        // GET only: no Owner command exists, and the staff paths need a staff session.
        $this->assertSame(405, $this->httpRequest('/owner/hr/summaries', ['lang' => 'ar'])->getStatusCode());
        $this->httpRequest('/owner/hr/summaries?lang=ar')->assertOk();
        $this->httpRequest('/staff/attendance/day-summaries', ['lang' => 'ar', 'idempotency_key' => $staffKey])->assertRedirect(route('login', ['lang' => 'ar']));
        $this->httpRequest('/owner/hr/summaries/999999/download?lang=ar')->assertNotFound();
        $this->assertSame(2, $this->database->table('attendance_day_summaries')->count());

        // Another staff account cannot read HR's summaries, and HR reads only its own.
        $this->http('late');
        $this->httpRequest('/staff/attendance/day-summaries/'.$delivered.'/download?lang=ar')->assertNotFound();
        $this->httpRequest('/owner/hr/summaries?lang=ar')->assertRedirect();
    }

    /** The key of the summary form on HR's home, as a browser would post it. */
    private function formKey(): string
    {
        $this->http('hr');
        $html = $this->httpRequest('/staff?lang=ar')->assertOk()->getContent();
        $at = strpos($html, 'data-hr-summary-form');
        $this->assertNotFalse($at);
        $this->assertSame(1, preg_match('/name="idempotency_key" value="([0-9a-f]{32})"/', substr($html, $at), $match));

        return $match[1];
    }

    /** Signs one account in over HTTP, signing the previous one out first. */
    private function http(string $actor): void
    {
        if ($this->httpUser === $actor) {
            return;
        }
        $this->enableHttp();
        if ($this->httpUser !== null) {
            $area = $this->httpUser === 'owner' ? 'owner' : 'staff';
            $this->httpRequest('/login?lang=ar')->assertRedirect(route($area.'.home', ['lang' => 'ar']));
            $this->httpRequest('/'.$area.'/logout', ['lang' => 'ar'])->assertRedirect(route('login', ['lang' => 'ar']));
        }
        $this->httpUser = $actor;
        $this->httpRequest('/login?lang=ar')->assertOk();
        if ($actor === 'owner') {
            $this->httpRequest('/login', ['account_code' => $this->credentials['account_code'], 'password' => $this->password, 'remember' => '0'])
                ->assertRedirect(route('owner.home', ['lang' => 'ar']));

            return;
        }
        $this->httpRequest('/login?lang=ar', ['account_code' => $this->actors[$actor]['code'], 'password' => self::PASSWORD])->assertRedirect(route('staff.home', ['lang' => 'ar']));
    }

    /** @return array<string, list<list<mixed>>> */
    private function sheets($response): array
    {
        $path = tempnam(sys_get_temp_dir(), 'crm-summary-');
        file_put_contents($path, $response->streamedContent());
        try {
            $reader = new Reader;
            $reader->open($path);
            $sheets = [];
            foreach ($reader->getSheetIterator() as $sheet) {
                foreach ($sheet->getRowIterator() as $row) {
                    $sheets[$sheet->getName()][] = $row->toArray();
                }
            }
            $reader->close();

            return $sheets;
        } finally {
            unlink($path);
        }
    }
}

/**
 * Scripted SMTP server behind the real Symfony SmtpTransport, after FinanceSmtpStream: no network and no real mail. It
 * refuses to run inside a database transaction and records what it accepted.
 */
class HrSummarySmtpStream extends AbstractStream
{
    private float $timeout = 0;

    /** @var array<string, string|Closure|null> */
    public array $replies = [];

    /** @var list<array{0: string, 1: string}> */
    public array $accepted = [];

    private string $recipient = '';

    private array $queue = [];

    private string $data = '';

    public function setTimeout(float $timeout): static
    {
        $this->timeout = $timeout;

        return $this;
    }

    public function getTimeout(): float
    {
        return $this->timeout;
    }

    public function disableTls(): static
    {
        return $this;
    }

    public function isTLS(): bool
    {
        return false;
    }

    public function setHost(string $host): static
    {
        return $this;
    }

    public function setPort(int $port): static
    {
        return $this;
    }

    public function initialize(): void
    {
        $this->queue = ["220 summary.test ESMTP\r\n"];
    }

    public function write(string $bytes, bool $debug = true): void
    {
        if (DB::connection('mariadb')->transactionLevel() !== 0) {
            throw new RuntimeException('SMTP inside transaction is forbidden.');
        }
        if (! $debug) {
            $this->data .= $bytes;

            return;
        }
        $verb = $bytes === "\r\n.\r\n" ? '.' : strtoupper((string) strtok(trim($bytes), ' :'));
        if ($verb === 'RCPT' && preg_match('/<([^>]+)>/', $bytes, $match) === 1) {
            $this->recipient = $match[1];
        }
        $default = ['EHLO' => "250-summary.test\r\n250 OK\r\n", 'DATA' => "354 go\r\n", '.' => "250 Ok: queued\r\n", 'QUIT' => "221 bye\r\n"][$verb] ?? "250 OK\r\n";
        $reply = array_key_exists($verb, $this->replies) ? $this->replies[$verb] : $default;
        $reply = $reply instanceof Closure ? $reply($this) : $reply;
        if ($verb === '.') {
            if (is_string($reply) && str_starts_with($reply, '250')) {
                $this->accepted[] = [$this->recipient, preg_replace('/(?:\A|(?<=\r\n))\./', '', $this->data)];
            }
            $this->data = '';
        }
        foreach ($reply === null ? [] : explode("\r\n", rtrim($reply, "\r\n")) as $line) {
            $this->queue[] = $line."\r\n";
        }
    }

    public function readLine(): string
    {
        if ($this->queue === []) {
            throw new TransportException('Connection timed out.');
        }

        return array_shift($this->queue);
    }

    public function flush(): void {}

    public function terminate(): void
    {
        $this->queue = [];
        $this->data = '';
    }

    protected function getReadConnectionDescription(): string
    {
        return 'summary.test';
    }
}
