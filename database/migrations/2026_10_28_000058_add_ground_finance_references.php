<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'mariadb') {
            throw new RuntimeException('Caesar CRM domain migrations require the MariaDB connection.');
        }
        // Ground transport files (D-054: 0-10, optional) share reservation_attachments through a real typed reference: exactly
        // one owner, an air ticket or a ground order, never polymorphic. The ticket foreign key is dropped and recreated unchanged
        // around the NULL change, so its name, rule and backing index stay identical; every other ticket check stays as it is.
        // MariaDB reparses existing CHECK expressions during ALTER. CHAR(10) in the old filename checks can inherit the
        // database default collation rather than the column's, so drop both in this same ALTER and restore equivalent
        // byte-wise LF checks immediately below. No table/database collation or filename rule is weakened.
        DB::statement(<<<'SQL'
            ALTER TABLE reservation_attachments
                DROP CONSTRAINT chk_reservation_attachments_original_name,
                DROP CONSTRAINT chk_reservation_attachments_safe_name,
                DROP FOREIGN KEY reservation_attachments_ticket_foreign
            SQL);
        DB::statement(<<<'SQL'
            ALTER TABLE reservation_attachments
                MODIFY air_ticket_id BIGINT UNSIGNED NULL,
                ADD COLUMN ground_transport_order_id BIGINT UNSIGNED NULL AFTER air_ticket_id,
                ADD KEY reservation_attachments_ground_id_index (ground_transport_order_id, id)
            SQL);
        DB::statement(<<<'SQL'
            ALTER TABLE reservation_attachments
                ADD CONSTRAINT reservation_attachments_ticket_foreign FOREIGN KEY (air_ticket_id) REFERENCES air_tickets (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                ADD CONSTRAINT reservation_attachments_ground_foreign FOREIGN KEY (ground_transport_order_id) REFERENCES ground_transport_orders (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                ADD CONSTRAINT chk_reservation_attachments_original_name CHECK (CHAR_LENGTH(TRIM(original_name)) > 0 AND LOCATE(BINARY CHAR(10), BINARY original_name) = 0),
                ADD CONSTRAINT chk_reservation_attachments_safe_name CHECK (CHAR_LENGTH(TRIM(safe_name)) > 0 AND LOCATE(BINARY CHAR(10), BINARY safe_name) = 0),
                ADD CONSTRAINT chk_reservation_attachments_owner CHECK ((air_ticket_id IS NULL) <> (ground_transport_order_id IS NULL))
            SQL);
        // Ground creation notices (D-091 pattern, no head approval) are the third typed finance owner. Visa and ticket columns, keys
        // and foreign keys are untouched (both owners are already nullable); only the owner and preparation checks widen, and the
        // ground previous/superseded links stay inside one order through the (ground_transport_order_id, id) self key.
        DB::statement(<<<'SQL'
            ALTER TABLE finance_notifications
                ADD COLUMN ground_transport_order_id BIGINT UNSIGNED NULL AFTER air_ticket_id,
                ADD UNIQUE KEY finance_notifications_ground_event_unique (ground_transport_order_id, record_version, event_type),
                ADD UNIQUE KEY finance_notifications_ground_id_unique (ground_transport_order_id, id),
                ADD KEY finance_notifications_ground_previous_index (ground_transport_order_id, previous_notification_id),
                ADD KEY finance_notifications_ground_superseded_index (ground_transport_order_id, superseded_by_id)
            SQL);
        // Materialize the new self-reference column/indexes before InnoDB resolves foreign-key metadata.
        DB::statement(<<<'SQL'
            ALTER TABLE finance_notifications
                ADD CONSTRAINT finance_notifications_ground_foreign FOREIGN KEY (ground_transport_order_id) REFERENCES ground_transport_orders (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                ADD CONSTRAINT finance_notifications_ground_previous_foreign FOREIGN KEY (ground_transport_order_id, previous_notification_id) REFERENCES finance_notifications (ground_transport_order_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                ADD CONSTRAINT finance_notifications_ground_superseded_by_foreign FOREIGN KEY (ground_transport_order_id, superseded_by_id) REFERENCES finance_notifications (ground_transport_order_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                DROP CONSTRAINT chk_finance_notifications_owner,
                ADD CONSTRAINT chk_finance_notifications_owner CHECK ((visa_request_id IS NOT NULL) + (air_ticket_id IS NOT NULL) + (ground_transport_order_id IS NOT NULL) = 1),
                DROP CONSTRAINT chk_finance_notifications_preparation,
                ADD CONSTRAINT chk_finance_notifications_preparation CHECK (
                    preparation_checked_at IS NULL OR ((air_ticket_id IS NOT NULL OR ground_transport_order_id IS NOT NULL) AND preparation_checked_at >= created_at)
                ),
                ADD CONSTRAINT chk_finance_notifications_ground_links CHECK (
                    ground_transport_order_id IS NULL OR (previous_notification_id IS NULL OR record_version > 1)
                )
            SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'mariadb') {
            throw new RuntimeException('Caesar CRM domain migrations require the MariaDB connection.');
        }
        // Checked before any DDL: a ground file, notice, snapshot or alert would otherwise lose its owner.
        if (DB::table('reservation_attachments')->whereNotNull('ground_transport_order_id')->exists()
            || DB::table('finance_notifications')->whereNotNull('ground_transport_order_id')->exists()
            || DB::table('finance_notification_attachments as s')->join('reservation_attachments as a', 'a.id', '=', 's.reservation_attachment_id')->whereNotNull('a.ground_transport_order_id')->exists()
            || DB::table('notification_events as e')->join('finance_notifications as n', 'n.id', '=', 'e.finance_notification_id')->whereNotNull('n.ground_transport_order_id')->exists()) {
            throw new RuntimeException('Refusing rollback of populated ground transport files or finance notifications.');
        }
        DB::statement(<<<'SQL'
            ALTER TABLE finance_notifications
                DROP CONSTRAINT chk_finance_notifications_ground_links,
                DROP CONSTRAINT chk_finance_notifications_preparation,
                ADD CONSTRAINT chk_finance_notifications_preparation CHECK (preparation_checked_at IS NULL OR (air_ticket_id IS NOT NULL AND preparation_checked_at >= created_at)),
                DROP CONSTRAINT chk_finance_notifications_owner,
                ADD CONSTRAINT chk_finance_notifications_owner CHECK ((visa_request_id IS NULL) <> (air_ticket_id IS NULL)),
                DROP FOREIGN KEY finance_notifications_ground_superseded_by_foreign,
                DROP FOREIGN KEY finance_notifications_ground_previous_foreign,
                DROP FOREIGN KEY finance_notifications_ground_foreign
            SQL);
        DB::statement(<<<'SQL'
            ALTER TABLE finance_notifications
                DROP INDEX finance_notifications_ground_event_unique,
                DROP INDEX finance_notifications_ground_id_unique,
                DROP INDEX finance_notifications_ground_previous_index,
                DROP INDEX finance_notifications_ground_superseded_index,
                DROP COLUMN ground_transport_order_id
            SQL);
        // Every remaining file is a ticket file, so the NOT NULL ticket shape is restored without losing or rewriting data.
        DB::statement(<<<'SQL'
            ALTER TABLE reservation_attachments
                DROP CONSTRAINT chk_reservation_attachments_owner,
                DROP FOREIGN KEY reservation_attachments_ground_foreign,
                DROP FOREIGN KEY reservation_attachments_ticket_foreign
            SQL);
        DB::statement(<<<'SQL'
            ALTER TABLE reservation_attachments
                DROP INDEX reservation_attachments_ground_id_index,
                DROP COLUMN ground_transport_order_id,
                MODIFY air_ticket_id BIGINT UNSIGNED NOT NULL
            SQL);
        DB::statement('ALTER TABLE reservation_attachments ADD CONSTRAINT reservation_attachments_ticket_foreign FOREIGN KEY (air_ticket_id) REFERENCES air_tickets (id) ON DELETE RESTRICT ON UPDATE RESTRICT');
    }
};
