# RES-B2-30 | Private B2 storage and monthly cleanup for reservation attachments

Status: opt-in, disabled by default. See docs/03-delivery/VERIFICATION.md for validation status.

## What changed

- **Backend per file.** Migration 000097 adds `reservation_attachments.storage_backend` (`local` or `b2`, default `local`) and `purged_at`. Every existing row becomes `local`. No row or file is moved or rewritten, and there is no live migration.
- **Storage.** `App\Reservations\ReservationAttachmentStore` is the only code that touches attachment bytes: write, stream, verify, presigned link, remove and connection check. B2 uses `Aws\S3\S3Client` from the AWS SDK. Nothing is signed by hand. While `RESERVATION_B2_ENABLED=true`, new files go to the bucket. Turning it off sends new files to local again. Each file is always read from the backend recorded on its row.
- **Upload.** Validation is unchanged and still runs on the server before anything is stored (finfo, extension, image or PDF header, size, name). B2 writes send a Content-MD5, which the service checks, then confirm the stored size and SHA-256 metadata. If any write fails, the call removes every object it wrote, each by version, and the original error is reported.
- **Download.** Permission checks are unchanged (`TicketRequests::attachment`, `TicketFileReadiness::usable`). After they pass, a B2 file gets a 302 redirect to a presigned GET. The link lasts 5 minutes and forces attachment, the MIME type and `no-store`. A missing object or changed metadata gives the same 404. Local files are served exactly as before.
- **Finance mail.** `FinanceMessage::spool` reads B2 rows through the store into the same private spool and applies the same size, SHA-256 and MIME checks. Visa is not affected. A purged file returns `attachment_missing`, so nothing is ever sent without its file.
- **Screens.** A purged file stays listed with the explicit `reservation_ticket_ui.file_purged` text and has no link. This applies to the ticket and ground detail pages. No new language keys.
- **Artisan.**
  - `php artisan reservations:attachments-usage` shows active bytes by backend, the pending subset and the last measured bucket usage. Unknown is not zero.
  - `php artisan reservations:attachments-storage-check` uses one random synthetic object under `crm-connection-check/`, which can never be an attachment key. It runs put, head, get and presign, deletes the object by version, then lists to confirm nothing remains. Output is step outcomes and AWS error codes only. It works before enabling B2.
  - `php artisan reservations:attachments-cleanup [--limit=100] [--execute]` does a dry run by default. `--execute` is refused unless `RESERVATION_ATTACHMENT_CLEANUP_ENABLED=true`.
- **Schedule.** The cleanup runs hourly through the 1st day of each month (Asia/Damascus), Staging only. It does nothing while the cleanup flag is off. Batches are bounded and the job never overlaps itself.

## Cleanup scope (`ReservationAttachmentCleanup`)

Bytes are removed only for files with `created_at` before the start of the current Damascus month. Files are kept when they are:

- already purged
- quarantined
- referenced by any finance notice not `delivered` or `superseded_by_correction` (still queued or retryable)
- for a flight or trip at or after the cutoff

`storage_key` is unique, so no other row shares the bytes. Each file is locked and checked again, then removed. On B2, every version and delete marker of that exact key is deleted by version ID, and the listing must come back empty. Only then is the file marked and an audit row written (`reservation_attachment.bytes_purged`, system actor, no key or path), all in one transaction. On failure the row is left unmarked, a failure audit is written, the error is logged by class only and the batch stops. An object that is already gone counts as removed, so a retry is safe.

The cleanup never touches records, revisions, notices, frozen snapshots, sent mail or remote mailboxes.

## Not done, by choice

- **Direct browser uploads to B2.** The server must read the bytes to validate them (finfo, getimagesize). Uploading direct would mean downloading again to validate, adding staging-object cleanup and changing the form. That adds risk and work without value at 10 files of 10 MB. Uploads still go through the server, so staff see no difference.
- **No version ID column.** Keys are random and written once, and removal lists and deletes every version of the key.

## Follow-up | 2026-12-30 | local fallback, offload, capacity and Owner alerts (owner-approved)

Off while `RESERVATION_B2_ENABLED=false`; that path is byte-for-byte the original local intake.

- **Local first.** With B2 on, intake writes the validated bytes to the private local disk and marks the row `offload_pending_at`. The employee's save never waits on B2 and looks the same as before. If the local fallback has no room, or the local write fails, the files go to B2 directly. Direct B2 writes need the circuit closed and the bucket below 95%. "No room" means over `RESERVATION_B2_LOCAL_CAP_BYTES` of pending files, or less than `RESERVATION_B2_LOCAL_RESERVE_BYTES` free on the disk.
- **Both unavailable.** Nothing is saved and the form returns 422 with its draft. The message is `reservation_storage.retry`: choose the files again and save in a few minutes. The idempotency rules are unchanged, so a retry cannot create a duplicate.
- **Offload.** `reservations:attachments-offload` runs every 15 minutes (Staging, only while B2 is on), takes up to 50 files and uses a MariaDB named lock. Each file goes through these steps:
  1. The local bytes are checked against the row.
  2. The file is uploaded with Content-MD5, then the size and SHA-256 metadata are checked.
  3. One conditional UPDATE switches the row to `b2` (only if it is still local, pending and not purged).
  4. Only then is the local copy removed.

  If the cleanup purged the file in the meantime, the uploaded copy is removed instead, so a purged file never comes back. A B2 failure opens the circuit and stops the batch. Files saved before B2, or while it was off, are never pending, so local originals are never deleted.
- **Circuit.** Any B2 failure on a request or in the offload opens the circuit for 15 minutes. While it is open, B2 is not called: uploads stay local and downloads of cloud-only files show `reservation_storage.download_retry`, never "removed". The next run after expiry probes B2 again. Request timeout is `RESERVATION_B2_TIMEOUT_SECONDS` (default 10, max 60), with one SDK retry.
- **Capacity.** When `RESERVATION_B2_CAPACITY_BYTES > 0`, the offload job lists every version in the bucket every `RESERVATION_B2_MEASURE_MINUTES` (default 60). Storage is never scanned on a request. Each level falls back only 5 points below its threshold:
  - 70%: log line only
  - 85%: Owner warning
  - 95%: new files stay local and the offload pauses
- **Owner alerts.** There are three alerts:
  - incident: the circuit is open or the bucket is full
  - recovered: healthy again and the backlog is empty
  - warning: the 85% level

  Each is sent once per transition, using flags on the locked `reservation_storage_state` row. They appear in the existing Owner inbox, menu and unread badge, in Arabic and English, with no link and no storage detail. Staff queries never include these kinds. There is no new page and no email.
- **Cleanup.** Purging also clears `offload_pending_at` and removes any leftover local copy of a B2 file.

### Gaps and setup

1. **File re-selection after a failed save.** When both stores fail, the browser cannot keep the chosen files. The draft fields are kept, but the files must be chosen again.
2. **Soft local cap.** Uploads running at the same time can each pass the cap check, so it can be exceeded by at most about 100 MB per concurrent request. The disk reserve applies the same way.
3. **Orphans.** If a direct B2 write fails and its cleanup also fails during the outage, an unreferenced object can remain. If the process crashes between the switch and removing the local copy, a local copy can remain. Both are private. The monthly cleanup removes leftovers for purged files. No sweeper was added.
4. **Turning B2 off during an incident.** The offload schedule stops, so pending files simply stay local and readable. No recovery alert is sent until B2 is enabled again.
5. **Missing objects.** A B2 object that is missing or changed for an active row is reported as temporary and logged. It is never shown as removed.
6. **Setup:**
   - schedule `schedule:run` every minute on Staging (already required)
   - set a capacity matching the B2 account cap
   - keep the bucket dedicated to reservations, because measurement counts the whole bucket
   - give the key ListBucket, Read, Write and Delete for this bucket only
7. **Table count.** Migration 97 now also adds the table `reservation_storage_state` and changes two `notification_events` checks. CI or verification scripts that count tables or migrations will see one more.

## Dependency (Codex)

`composer install` (needed for the `request_checksum_calculation` and `response_checksum_validation` options). It brings `guzzlehttp/guzzle` and `guzzlehttp/psr7`. The Flysystem S3 adapter is not needed. The lock file includes aws/aws-sdk-php 3.416.1. The release includes the S3 models and shared metadata. CI exercises presigning in the extracted artifact. Local mode does not load the SDK.

## Blockers and owner questions

1. **Correction after purge (finance).** Correcting a ticket from an earlier month freezes its purged files into a new notice. That notice stays held or missing and is never sent without its files. Decide whether a correction notice should be sent with a "file removed" note. That would be a finance change, outside this task.
2. **Local files are cleaned too.** "Prior months' reservation attachments" was read as both backends. If only B2 should be cleaned, add `storage_backend = 'b2'` to the eligibility rule.
3. **Exclusions chosen here:** quarantined files and upcoming flights or trips. Confirm or remove them.
4. **B2 compatibility not verified against a real bucket:** `response-content-disposition` on presigned GETs, SDK checksum settings, path-style endpoint. Run the check command on Staging with a key limited to this bucket before enabling.
5. **The bucket must stay private.** Bucket lifecycle rules must not keep or remove versions differently than the cleanup expects. Configure this in B2, not in code.

## Verification for Codex

```
composer install
vendor/bin/pint --test app/Reservations app/Notifications/CalendarInbox.php app/Http/Controllers/NotificationController.php lang/ar/reservation_storage.php lang/en/reservation_storage.php app/Finance/FinanceMessage.php app/Http/Controllers/TicketAttachmentController.php config/reservations.php routes/console.php database/migrations/2026_12_30_000097_add_reservation_attachment_storage.php tests/Support/FakeB2.php tests/Unit/ReservationAttachmentStoreTest.php tests/Unit/TicketPendingUploadsTest.php tests/Unit/TicketReleaseViewTest.php tests/Feature/ReservationB2AttachmentsTest.php tests/Feature/ReservationAttachmentsSchemaTest.php
php -d memory_limit=512M vendor/bin/phpunit tests/Unit/ReservationAttachmentStoreTest.php tests/Unit/TicketPendingUploadsTest.php tests/Unit/TicketReleaseViewTest.php
# MariaDB (CI or a disposable database): migrate 96 to 97, roll back 97, migrate again, then:
php -d memory_limit=512M vendor/bin/phpunit tests/Feature/ReservationB2AttachmentsTest.php tests/Feature/ReservationAttachmentsSchemaTest.php tests/Feature/TicketTestReleaseHttpTest.php tests/Feature/NotificationCenterHttpTest.php tests/Feature/OwnerNotificationMenuTest.php tests/Feature/CalendarInboxTest.php tests/Feature/GroundFinanceSchemaTest.php tests/Feature/ArgoReportsSchemaTest.php tests/Feature/AnnouncementsSchemaTest.php tests/Feature/AttendanceExportSchemaTest.php tests/Feature/TicketAutomaticTestFilesTest.php tests/Feature/GroundCreationTest.php tests/Feature/GroundFinanceTest.php tests/Feature/OwnerTicketCorrectionTest.php tests/Feature/FinanceNotificationSchemaTest.php
# then the full Unit and Feature suites, since ticketRowColumns now reads the two new columns
```

The MariaDB workflow includes the storage test and rollback/recreation of migration 97.
