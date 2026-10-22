<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'mariadb') {
            throw new RuntimeException('Caesar CRM domain migrations require the MariaDB connection.');
        }
        // One row per delivery attempt to one finance recipient snapshot (D-145, D-146, D-156). An attempt is open from its
        // start until the sender records a terminal result once; open_marker is 1 while open and NULL afterwards, so the unique
        // key allows one open attempt per recipient and any closed history. failed/unknown keep a short safe code, never the
        // raw transport error or an address. These rows do not prove the manual actor was authorized, that closed history
        // stays unchanged or that the transport was real: the future sender owns those.
        DB::statement(<<<'SQL'
            CREATE TABLE finance_delivery_attempts (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                finance_recipient_id BIGINT UNSIGNED NOT NULL,
                attempt_number INT UNSIGNED NOT NULL,
                trigger_kind VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                actor_user_id BIGINT UNSIGNED NULL,
                scheduled_at DATETIME(6) NOT NULL,
                started_at DATETIME(6) NOT NULL,
                finished_at DATETIME(6) NULL,
                result VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NULL,
                safe_error_code VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
                open_marker TINYINT UNSIGNED AS (IF(finished_at IS NULL, 1, NULL)) PERSISTENT,
                PRIMARY KEY (id),
                UNIQUE KEY finance_delivery_attempts_number_unique (finance_recipient_id, attempt_number),
                UNIQUE KEY finance_delivery_attempts_open_unique (finance_recipient_id, open_marker),
                KEY finance_delivery_attempts_recipient_started_index (finance_recipient_id, started_at, id),
                KEY finance_delivery_attempts_actor_index (actor_user_id),
                CONSTRAINT finance_delivery_attempts_recipient_foreign FOREIGN KEY (finance_recipient_id) REFERENCES finance_recipients (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT finance_delivery_attempts_actor_foreign FOREIGN KEY (actor_user_id) REFERENCES users (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT chk_finance_delivery_attempts_number CHECK (attempt_number >= 1),
                CONSTRAINT chk_finance_delivery_attempts_trigger CHECK (BINARY trigger_kind IN ('automatic', 'manual')),
                CONSTRAINT chk_finance_delivery_attempts_actor CHECK ((BINARY trigger_kind = 'manual') = (actor_user_id IS NOT NULL)),
                CONSTRAINT chk_finance_delivery_attempts_times CHECK (
                    started_at >= scheduled_at AND (finished_at IS NULL OR finished_at >= started_at)
                ),
                CONSTRAINT chk_finance_delivery_attempts_completion CHECK ((finished_at IS NULL) = (result IS NULL)),
                CONSTRAINT chk_finance_delivery_attempts_result CHECK (result IS NULL OR BINARY result IN ('delivered', 'failed', 'unknown')),
                CONSTRAINT chk_finance_delivery_attempts_error CHECK (
                    (safe_error_code IS NULL) = (result IS NULL OR BINARY result = 'delivered')
                    AND (safe_error_code IS NULL OR (
                        BINARY safe_error_code REGEXP '^[a-z][a-z0-9]*(_[a-z0-9]+)*$'
                        AND BINARY safe_error_code NOT REGEXP '[[:space:][:cntrl:]]'
                    ))
                )
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'mariadb') {
            throw new RuntimeException('Caesar CRM domain migrations require the MariaDB connection.');
        }
        if (DB::table('finance_delivery_attempts')->exists()) {
            throw new RuntimeException('Refusing rollback of populated finance delivery attempts.');
        }
        Schema::drop('finance_delivery_attempts');
    }
};
