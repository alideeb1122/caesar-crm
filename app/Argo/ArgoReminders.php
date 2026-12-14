<?php

namespace App\Argo;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\DB;

/**
 * The internal follow-up reminder of Argo tickets (D-288): at most one grouped in-CRM popup per head and Damascus day,
 * listing the department's open and under-review tickets submitted at least 24 hours ago, with links to their details.
 * Nothing is emailed, pushed or added to the notification center. The day's row is written in the same locked account
 * transaction that reads the tickets, so two tabs or two clicks never show it twice; a day without overdue tickets writes
 * nothing, so the popup can still appear later that day once a ticket reaches 24 hours.
 */
final class ArgoReminders
{
    public const LIMIT = 20;

    private const TIMEZONE = 'Asia/Damascus';

    public function __construct(private readonly ArgoAccess $access, private readonly ArgoTickets $tickets) {}

    /** @return array{date: string, count: int, tickets: list<object>}|null the popup to show now, or null */
    public function claim(Session $session): ?array
    {
        return $this->access->asHead($session, function (object $head): ?array {
            $database = DB::connection('mariadb');
            $now = $database->selectOne('SELECT UTC_TIMESTAMP(6) AS now')->now;
            $date = (new DateTimeImmutable($now, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone(self::TIMEZONE))->format('Y-m-d');
            if ($database->table('argo_reminder_days')->where('user_id', $head->id)->where('reminder_date', $date)->exists()) {
                return null;
            }
            $count = $this->tickets->overdueCount($head->department_id);
            if ($count === 0) {
                return null;
            }
            $database->table('argo_reminder_days')->insert(['user_id' => $head->id, 'reminder_date' => $date, 'ticket_count' => $count, 'shown_at' => $now]);

            return ['date' => $date, 'count' => $count, 'tickets' => $this->tickets->overdue($head->department_id, self::LIMIT)];
        });
    }
}
