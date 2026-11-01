<?php

namespace Tests\Feature;

use App\Attendance\AttendanceCorrections;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\DB;
use Tests\Support\AttendanceTestCase;

/** Independent PHP processes, persisted real logins and real InnoDB locks; no domain or database doubles. */
class AttendanceCorrectionsRaceTest extends AttendanceTestCase
{
    private const WORKER = <<<'PHP'
        [$base, $directory, $id, $timestamp, $command, $key, $payload] = array_slice($argv, 1);
        require $base.'/vendor/autoload.php';
        $app = require $base.'/bootstrap/app.php';
        $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
        config()->set('database.connections.mariadb', array_merge(config('database.connections.mariadb'), [
            'url' => null, 'host' => '127.0.0.1', 'port' => 3306, 'database' => 'crm_ci_test',
            'username' => getenv('CRM_MARIADB_USERNAME'), 'password' => getenv('CRM_MARIADB_PASSWORD'),
            'unix_socket' => '', 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci',
        ]));
        config()->set('session.driver', 'file');
        try {
            $database = Illuminate\Support\Facades\DB::connection('mariadb');
            $database->statement('SET timestamp = '.(int) $timestamp);
            $database->statement('SET SESSION innodb_lock_wait_timeout = 10');
            $session = new Illuminate\Session\Store('owner', new Illuminate\Session\FileSessionHandler(new Illuminate\Filesystem\Filesystem, $directory, 120), $id);
            $session->start();
            echo json_encode(['connection' => (int) $database->selectOne('SELECT CONNECTION_ID() AS id')->id])."\n";
            flush();
            $input = json_decode($payload, true, flags: JSON_THROW_ON_ERROR);
            $result = $command === 'clock_out'
                ? app(App\Attendance\AttendanceClock::class)->clockOut($session, $key, $input)
                : app(App\Attendance\AttendanceCorrections::class)->correctTime($session, $key, $input);
            echo json_encode(['ok' => true, 'result' => $result]);
        } catch (Illuminate\Validation\ValidationException $error) {
            echo json_encode(['ok' => false, 'errors' => $error->errors()]);
        } catch (Throwable $error) {
            echo json_encode(['failure' => $error::class]);
            exit(1);
        }
        PHP;

    public function test_hr_correction_and_employee_exit_of_the_same_version_have_one_winner_and_no_partial_loser(): void
    {
        $this->recorder();
        $this->member('hr', 'hr', $this->department('HR'));
        $this->moveTo('2026-11-01 09:00');
        $started = $this->clockIn();
        $original = (array) $this->database->table('attendance_events')->sole();
        $this->tick(60);
        $results = $this->race([$this->staff['id']], [
            [$this->actors['hr']['session'], 'correct_time', ['session_id' => $started['session']['id'], 'version' => 1,
                'start_at_utc' => $this->utc('2026-11-01 08:50'), 'reason' => 'Documented start correction']],
            [$this->staffSession, 'clock_out', ['session_id' => $started['session']['id'], 'version' => 1, 'type' => 'regular']],
        ]);
        usort($results, fn (array $left, array $right): int => $right['ok'] <=> $left['ok']);
        $this->assertTrue($results[0]['ok']);
        $this->assertSame(['ok' => false, 'errors' => ['attendance' => [__('attendance.session_stale')]]], $results[1]);
        $row = $this->database->table('attendance_sessions')->sole();
        $corrected = isset($results[0]['result']['adjustment']);
        $this->assertSame([$corrected ? 'open' : 'completed', 2], [$row->status, (int) $row->version]);
        $this->assertSame($original, (array) $this->database->table('attendance_events')->where('id', $original['id'])->sole());
        $this->assertSame($corrected ? 1 : 2, $this->database->table('attendance_events')->count());
        $this->assertSame($corrected ? 1 : 0, $this->database->table('attendance_adjustments')->count());
        $this->assertSame($corrected ? 1 : 0, $this->database->table('attendance_session_anchors')->count());
        $this->assertSame(2, $this->database->table('audit_events')->where('event_type', 'like', 'attendance.%')->count());
        $this->assertSame(2, $this->database->table('command_attempts')->where('command_type', 'like', 'attendance.%')->where('state', 'completed')->count());
        $this->assertSame(0, $this->database->table('command_attempts')->where('state', 'processing')->count());
    }

    public function test_two_hr_actors_correcting_each_others_historical_periods_finish_without_a_lock_cycle(): void
    {
        $this->recorder('hr');
        $this->member('other_hr', 'hr', $this->staff['department']);
        $this->moveTo('2026-11-01 10:00');
        $periods = [];
        foreach (['staff', 'other_hr'] as $name) {
            $periods[$name] = app(AttendanceCorrections::class)->addSession($this->staffSession, $this->key(), [
                'user_id' => $this->actors[$name]['id'], 'department_id' => $this->staff['department'], 'type' => 'regular',
                'start_at_utc' => $this->utc('2026-10-31 08:00'), 'end_at_utc' => $this->utc('2026-10-31 16:00'),
                'eligible_attestation' => true, 'reason' => 'HR attests this historical period required attendance',
            ])['session'];
        }
        $originals = $this->database->table('attendance_adjustments')->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all();
        // A successful Laravel transaction retry must not conceal the actor/mutex deadlock this race guards against.
        $deadlocks = $this->database->selectOne("SHOW GLOBAL STATUS LIKE 'Innodb_deadlocks'")->Value;
        $results = $this->race([$this->staff['id'], $this->actors['other_hr']['id']], [
            [$this->staffSession, 'correct_time', ['session_id' => $periods['other_hr']['id'], 'version' => 1,
                'start_at_utc' => $this->utc('2026-10-31 07:50'), 'reason' => 'Correct other HR historical start']],
            [$this->actors['other_hr']['session'], 'correct_time', ['session_id' => $periods['staff']['id'], 'version' => 1,
                'start_at_utc' => $this->utc('2026-10-31 07:50'), 'reason' => 'Correct first HR historical start']],
        ]);
        foreach ($results as $result) {
            $this->assertTrue($result['ok']);
            $this->assertSame(['completed', 2], [$result['result']['session']['status'], $result['result']['session']['version']]);
        }
        $this->assertSame($deadlocks, $this->database->selectOne("SHOW GLOBAL STATUS LIKE 'Innodb_deadlocks'")->Value);
        $this->assertSame([2, 2], $this->database->table('attendance_sessions')->orderBy('id')->pluck('version')->map(fn ($version): int => (int) $version)->all());
        foreach ($originals as $original) {
            $this->assertSame($original, (array) $this->database->table('attendance_adjustments')->where('id', $original['id'])->sole());
        }
        $this->assertSame(0, $this->database->table('attendance_events')->count());
        $this->assertSame(4, $this->database->table('attendance_adjustments')->count());
        $this->assertSame(4, $this->database->table('audit_events')->where('event_type', 'like', 'attendance.%')->count());
        $this->assertSame(4, $this->database->table('command_attempts')->where('command_type', 'like', 'attendance.%')->where('state', 'completed')->count());
        $this->assertSame(0, $this->database->table('command_attempts')->where('state', 'processing')->count());
    }

    /** Both children must actually queue on the peer's user locks before it releases them. */
    private function race(array $userIds, array $commands): array
    {
        config()->set('database.connections.attendance_race_peer', config('database.connections.mariadb'));
        $peer = DB::connection('attendance_race_peer');
        $workers = [];
        try {
            $peer->beginTransaction();
            $peer->table('users')->whereIn('id', $userIds)->orderBy('id')->lockForUpdate()->get();
            foreach ($commands as [$session, $command, $input]) {
                $workers[] = $this->startWorker($session, $command, $input);
            }
            $connections = array_map(fn (array $worker): int => $worker['connection'], $workers);
            $deadline = microtime(true) + 20;
            do {
                usleep(50000);
                $waiting = $this->database->table('information_schema.PROCESSLIST')->whereIn('ID', $connections)
                    ->where('INFO', 'like', '%for update%')->where('INFO', 'like', '%users%')->count();
            } while ($waiting !== 2 && microtime(true) < $deadline);
            $this->assertSame(2, $waiting, 'Both real processes must reach the locked users, not run sequentially.');
            $peer->rollBack();

            return array_map(fn (array $worker): array => $this->finishWorker($worker), $workers);
        } finally {
            while ($peer->transactionLevel() > 0) {
                $peer->rollBack();
            }
            DB::purge('attendance_race_peer');
            foreach ($workers as $worker) {
                $this->closeWorker($worker);
            }
        }
    }

    private function startWorker(Store $session, string $command, array $input): array
    {
        $session->save();
        $process = proc_open([PHP_BINARY, '-r', self::WORKER, base_path(), $this->sessionDirectory, $session->getId(),
            (string) $this->now, $command, $this->key(), json_encode($input, JSON_THROW_ON_ERROR)],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $this->assertIsResource($process);
        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $output = '';
        $deadline = microtime(true) + 20;
        do {
            $output .= stream_get_contents($pipes[1]);
            if (str_contains($output, "\n")) {
                [$ready, $rest] = explode("\n", $output, 2);
                $connection = json_decode($ready, true)['connection'] ?? null;
                if (is_int($connection)) {
                    return ['process' => $process, 'pipes' => $pipes, 'connection' => $connection, 'output' => $rest];
                }
                break;
            }
            usleep(20000);
        } while (proc_get_status($process)['running'] && microtime(true) < $deadline);
        $this->closeWorker(['process' => $process, 'pipes' => $pipes]);
        $this->fail('The attendance worker did not establish its real database connection.');
    }

    private function finishWorker(array $worker): array
    {
        $output = $worker['output'];
        $deadline = microtime(true) + 25;
        do {
            $output .= stream_get_contents($worker['pipes'][1]);
            stream_get_contents($worker['pipes'][2]);
            $status = proc_get_status($worker['process']);
            if (! $status['running']) {
                $output .= stream_get_contents($worker['pipes'][1]);
                $result = json_decode($output, true);
                $this->assertSame(0, $status['exitcode'], 'A race worker must not deadlock, time out or fail.');
                $this->assertIsArray($result);
                $this->assertArrayHasKey('ok', $result);

                return $result;
            }
            usleep(20000);
        } while (microtime(true) < $deadline);
        $this->fail('Attendance race worker exceeded its bounded completion time.');
    }

    private function closeWorker(array $worker): void
    {
        if (proc_get_status($worker['process'])['running']) {
            proc_terminate($worker['process'], 9);
        }
        foreach ([1, 2] as $pipe) {
            fclose($worker['pipes'][$pipe]);
        }
        proc_close($worker['process']);
    }
}
