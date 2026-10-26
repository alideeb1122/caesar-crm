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
        // Air ticket creation notices (D-091/D-145) join the shared finance tables through real typed references: exactly one
        // business owner per notification and per attachment snapshot. The visa foreign keys that include visa_request_id are
        // dropped and recreated unchanged around the NULL change, so the visa shape and its same-request links stay identical.
        // Ticket previous/superseded links stay inside one ticket through the (air_ticket_id, id) self key. preparation_checked_at is the
        // last time TicketFinancePreparation inspected a waiting ticket notice, so its bounded batch rotates fairly through the queue.
        DB::statement('ALTER TABLE finance_notifications
            DROP FOREIGN KEY finance_notifications_request_foreign,
            DROP FOREIGN KEY finance_notifications_version_foreign,
            DROP FOREIGN KEY finance_notifications_previous_foreign,
            DROP FOREIGN KEY finance_notifications_superseded_by_foreign');
        DB::statement(<<<'SQL'
            ALTER TABLE finance_notifications
                MODIFY visa_request_id BIGINT UNSIGNED NULL,
                ADD COLUMN air_ticket_id BIGINT UNSIGNED NULL AFTER visa_request_id,
                ADD COLUMN preparation_checked_at DATETIME(6) NULL AFTER next_attempt_at,
                ADD KEY finance_notifications_ticket_preparation_index (status, next_attempt_at, preparation_checked_at, id),
                ADD UNIQUE KEY finance_notifications_ticket_event_unique (air_ticket_id, record_version, event_type),
                ADD UNIQUE KEY finance_notifications_ticket_id_unique (air_ticket_id, id),
                ADD KEY finance_notifications_ticket_previous_index (air_ticket_id, previous_notification_id),
                ADD KEY finance_notifications_ticket_superseded_index (air_ticket_id, superseded_by_id)
            SQL);
        // Materialize the new self-reference columns/indexes before InnoDB resolves foreign-key metadata.
        DB::statement(<<<'SQL'
            ALTER TABLE finance_notifications
                ADD CONSTRAINT finance_notifications_request_foreign FOREIGN KEY (visa_request_id) REFERENCES visa_requests (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                ADD CONSTRAINT finance_notifications_version_foreign FOREIGN KEY (visa_request_id, record_version) REFERENCES visa_request_versions (visa_request_id, version_number) ON DELETE RESTRICT ON UPDATE RESTRICT,
                ADD CONSTRAINT finance_notifications_previous_foreign FOREIGN KEY (visa_request_id, previous_notification_id) REFERENCES finance_notifications (visa_request_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                ADD CONSTRAINT finance_notifications_superseded_by_foreign FOREIGN KEY (visa_request_id, superseded_by_id) REFERENCES finance_notifications (visa_request_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                ADD CONSTRAINT finance_notifications_ticket_foreign FOREIGN KEY (air_ticket_id) REFERENCES air_tickets (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                ADD CONSTRAINT finance_notifications_ticket_previous_foreign FOREIGN KEY (air_ticket_id, previous_notification_id) REFERENCES finance_notifications (air_ticket_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                ADD CONSTRAINT finance_notifications_ticket_superseded_by_foreign FOREIGN KEY (air_ticket_id, superseded_by_id) REFERENCES finance_notifications (air_ticket_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                ADD CONSTRAINT chk_finance_notifications_owner CHECK ((visa_request_id IS NULL) <> (air_ticket_id IS NULL)),
                ADD CONSTRAINT chk_finance_notifications_preparation CHECK (preparation_checked_at IS NULL OR (air_ticket_id IS NOT NULL AND preparation_checked_at >= created_at)),
                ADD CONSTRAINT chk_finance_notifications_ticket_links CHECK (
                    air_ticket_id IS NULL OR (previous_notification_id IS NULL OR record_version > 1)
                )
            SQL);
        DB::statement('ALTER TABLE finance_notification_attachments DROP FOREIGN KEY finance_notification_attachments_visa_foreign');
        DB::statement(<<<'SQL'
            ALTER TABLE finance_notification_attachments
                MODIFY visa_attachment_id BIGINT UNSIGNED NULL,
                ADD COLUMN reservation_attachment_id BIGINT UNSIGNED NULL AFTER visa_attachment_id,
                ADD UNIQUE KEY finance_notification_attachments_reservation_pair_unique (finance_notification_id, reservation_attachment_id),
                ADD KEY finance_notification_attachments_reservation_index (reservation_attachment_id),
                ADD CONSTRAINT finance_notification_attachments_visa_foreign FOREIGN KEY (visa_attachment_id) REFERENCES visa_attachments (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                ADD CONSTRAINT finance_notification_attachments_reservation_foreign FOREIGN KEY (reservation_attachment_id) REFERENCES reservation_attachments (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                ADD CONSTRAINT chk_finance_notification_attachments_owner CHECK ((visa_attachment_id IS NULL) <> (reservation_attachment_id IS NULL))
            SQL);
        // A ticket notice's delivery failure alert comes from the reservations module; the kind stays the finance failure.
        DB::statement(<<<'SQL'
            ALTER TABLE notification_events
                DROP CONSTRAINT chk_notification_events_kind_source,
                ADD CONSTRAINT chk_notification_events_kind_source CHECK (BINARY kind = 'finance_delivery_failed' AND BINARY source_module IN ('visa', 'reservations'))
            SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'mariadb') {
            throw new RuntimeException('Caesar CRM domain migrations require the MariaDB connection.');
        }
        if (DB::table('finance_notifications')->whereNotNull('air_ticket_id')->exists()
            || DB::table('finance_notification_attachments')->whereNotNull('reservation_attachment_id')->exists()
            || DB::table('notification_events')->where('source_module', 'reservations')->exists()) {
            throw new RuntimeException('Refusing rollback of populated air ticket finance notifications.');
        }
        DB::statement(<<<'SQL'
            ALTER TABLE notification_events
                DROP CONSTRAINT chk_notification_events_kind_source,
                ADD CONSTRAINT chk_notification_events_kind_source CHECK (BINARY kind = 'finance_delivery_failed' AND BINARY source_module = 'visa')
            SQL);
        // Every remaining row is a visa row, so the NOT NULL visa shape is restored without losing or rewriting data.
        DB::statement(<<<'SQL'
            ALTER TABLE finance_notification_attachments
                DROP CONSTRAINT chk_finance_notification_attachments_owner,
                DROP FOREIGN KEY finance_notification_attachments_reservation_foreign,
                DROP FOREIGN KEY finance_notification_attachments_visa_foreign
            SQL);
        DB::statement(<<<'SQL'
            ALTER TABLE finance_notification_attachments
                DROP INDEX finance_notification_attachments_reservation_pair_unique,
                DROP INDEX finance_notification_attachments_reservation_index,
                DROP COLUMN reservation_attachment_id,
                MODIFY visa_attachment_id BIGINT UNSIGNED NOT NULL,
                ADD CONSTRAINT finance_notification_attachments_visa_foreign FOREIGN KEY (visa_attachment_id) REFERENCES visa_attachments (id) ON DELETE RESTRICT ON UPDATE RESTRICT
            SQL);
        DB::statement(<<<'SQL'
            ALTER TABLE finance_notifications
                DROP CONSTRAINT chk_finance_notifications_ticket_links,
                DROP CONSTRAINT chk_finance_notifications_owner,
                DROP CONSTRAINT chk_finance_notifications_preparation,
                DROP FOREIGN KEY finance_notifications_ticket_superseded_by_foreign,
                DROP FOREIGN KEY finance_notifications_ticket_previous_foreign,
                DROP FOREIGN KEY finance_notifications_ticket_foreign,
                DROP FOREIGN KEY finance_notifications_request_foreign,
                DROP FOREIGN KEY finance_notifications_version_foreign,
                DROP FOREIGN KEY finance_notifications_previous_foreign,
                DROP FOREIGN KEY finance_notifications_superseded_by_foreign
            SQL);
        DB::statement(<<<'SQL'
            ALTER TABLE finance_notifications
                DROP INDEX finance_notifications_ticket_event_unique,
                DROP INDEX finance_notifications_ticket_id_unique,
                DROP INDEX finance_notifications_ticket_previous_index,
                DROP INDEX finance_notifications_ticket_superseded_index,
                DROP INDEX finance_notifications_ticket_preparation_index,
                DROP COLUMN preparation_checked_at,
                DROP COLUMN air_ticket_id,
                MODIFY visa_request_id BIGINT UNSIGNED NOT NULL
            SQL);
        DB::statement(<<<'SQL'
            ALTER TABLE finance_notifications
                ADD CONSTRAINT finance_notifications_request_foreign FOREIGN KEY (visa_request_id) REFERENCES visa_requests (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                ADD CONSTRAINT finance_notifications_version_foreign FOREIGN KEY (visa_request_id, record_version) REFERENCES visa_request_versions (visa_request_id, version_number) ON DELETE RESTRICT ON UPDATE RESTRICT,
                ADD CONSTRAINT finance_notifications_previous_foreign FOREIGN KEY (visa_request_id, previous_notification_id) REFERENCES finance_notifications (visa_request_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                ADD CONSTRAINT finance_notifications_superseded_by_foreign FOREIGN KEY (visa_request_id, superseded_by_id) REFERENCES finance_notifications (visa_request_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT
            SQL);
    }
};
