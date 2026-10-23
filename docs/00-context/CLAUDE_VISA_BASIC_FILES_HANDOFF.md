# Claude handoff — V-BASIC2 basic visa file lifecycle (D-254/D-255)

Stage: implementation. Base `5b6bca5`, branch `feature/s03-visa-catalog-management`. Nothing was staged, committed, pushed or deployed, and no live DB, SMTP, hosting or `tools/ops` was touched. **ALL PATHS RELEASED.**

## Semantics chosen

1. **One readiness rule** in `app/Visa/VisaFileReadiness.php`. It is used by entry correction, change requests, initial approval, the head queue and detail (as PHP and as SQL), the change screens, finance snapshots (`FinanceNotifications::files`) and the finance byte check (`FinanceMessage::files`).
   - A file set is ready when all of these hold:
     - it has 1-10 distinct IDs;
     - every file belongs to this request and is not removed;
     - every file has an allowed context: `approved`, or `approved`+`proposed` for a candidate being accepted;
     - every file is usable.
   - A file is usable when it is `available`, or when it is `pending_scan` **with a D-254 release whose `sha256_snapshot` equals the file's sha256** while the exception is active.
   - The exception is active only when `app()->environment() === 'staging'` **and** `config('visa.unscanned_test_release') === true`. In Production it is never active, whatever the flag or the stored release rows say.
   - `preparation_status = ready` is still required, except while the exception is active. The exception stands in for the missing scanner. Nothing writes `ready`, `available`, `scanned_at` or `available_at`.
2. **D-254 release** (`VisaTestRelease`, `POST staff/visa/requests/{id}/files/release`):
   - The head is re-authorized inside the transaction, and the request is checked against the head's own department. Environment and flag are checked twice.
   - The posted IDs must be `pending_scan` and not removed, and the private bytes are re-hashed against the recorded sha256.
   - It writes one `visa_attachment_test_releases` row per file plus an audit row `visa_attachment.test_released`. Releasing the same file again is a no-op.
   - The review and change screens offer the button. It names exactly the shown pending files: the current version plus the open round's or proposal's proposed set.
   - When the exception is active, the head queue also lists requests that are not yet ready, so real pending requests can be reached.
3. **Scoped download** (`GET staff/visa/requests/{id}/files/{fileId}`, `VisaAttachmentDownloads`):
   - Allowed for the current VISA head of the same department, or the creating employee. Anyone else gets a 404.
   - Only usable files are served. The bytes are re-hashed and their size checked before serving.
   - Response headers: `attachment`, `no-store, private`, `nosniff`, a sandbox CSP, and `X-Caesar-File-Scan: unscanned|scanned`.
   - No storage key or path is ever rendered.
4. **Finance:**
   - Snapshots accept only usable approved files.
   - When a frozen payload includes released files, it gets an `unscanned_files` list (safe names). `FinanceMessage::render` then prints the `finance_mail.unscanned` warning in both HTML and text.
   - The byte check runs the same shared rule again at send time, so Production refuses (`attachment_unavailable`) even with a frozen payload, release rows and the flag set.
5. **File intake** (`VisaFileCandidate`):
   - The file set is the selectable field `attachments`.
     - In entry correction the head returns it.
     - In a change it is ticked by the employee on propose, or flagged by the head for resubmit.
   - The employee posts `keep_files[]` and new `attachments[]`. Kept IDs must appear in the server anchor (the base version, or the previous proposal for a change resubmit), and must be present and not quarantined or removed. The total must be 1-10.
   - New bytes go through `VisaPendingUploads` inspection and staging (MIME, extension, content, size, sha256, private disk). They are inserted as `proposed` + `pending_scan` rows.
   - The command hash covers the keep list plus, for each new file in order, its `[name, mime, size, sha256]`. The same key with the same files replays; different files are refused with `idempotency_key`.
   - Staged bytes are removed on replay, and on any failure that left no row referencing them. If the database cannot be asked, the bytes are kept rather than risk deleting committed files.
   - Acceptance requires the candidate set to be ready, then `publish` turns its `proposed` rows into `approved` and writes the new version snapshot.
   - Older version snapshots, older proposals and notices are never rewritten.
   - Rejection publishes nothing. A rejected entry round's proposed rows stay `proposed`, unreferenced by any version.
6. **D-255 order:**
   - `VisaChangeRequests` refuses **every new** change command while the current version is unlocked (`visa_change.initial_approval_required`, field `review`). Replays still answer first.
   - Changes are possible only on the lock of the initial approval (`VisaChangeEligibility`). A version locked by an approved change stays closed (D-152).
   - `VisaChangeReviews::locked` matches this rule, so the employee change form is closed before the initial approval.
   - No accepted history is rewritten.
   - **Known consequence:** a legacy change request already open on an unlocked version can no longer be claimed or decided. The active guard then also blocks initial approval. No such data is known; on Staging it would need an owner decision, not a silent bypass.
7. Native forms:
   - Both employee forms are now `multipart/form-data`.
   - No-JavaScript picker and select redraws keep every typed value, the key and the ticked `keep_files`.
   - The browser cannot keep chosen files, so after any redraw the form shows `visa_files.reselect`. Nothing pretends to keep them.
   - A newly ticked file set starts with every anchor file kept (`files_shown` marker).

## Changed paths

- New:
  - `app/Visa/{VisaFileReadiness,VisaFileCandidate,VisaTestRelease,VisaAttachmentDownloads}.php`
  - `app/Http/Controllers/VisaAttachmentController.php`
  - `config/visa.php`
  - `database/migrations/2026_10_23_000044_allow_proposed_visa_attachments.php`
  - `database/migrations/2026_10_23_000045_create_visa_attachment_test_releases_table.php`
  - `lang/{ar,en}/visa_files.php`
  - `resources/views/visa/requests/{_file_items,_file_intake}.blade.php`
  - `resources/views/visa/reviews/_release.blade.php`
  - `tests/Feature/{VisaBasicFilesTest,VisaBasicFilesSchemaTest}.php`
  - this handoff
- The three new partials are small shared view partials inside the owned `resources/views/visa/`. Codex please confirm they are acceptable under the "existing partials" wording.
- Modified:
  - `app/Visa/{VisaEntryCorrection,VisaChangeRequests,VisaChangeReviews,VisaInitialApproval,HeadVisaReviews,EmployeeVisaRequests}.php`
  - `app/Finance/{FinanceNotifications,FinanceMessage}.php`
  - `app/Http/Controllers/{EmployeeVisaCorrectionController,EmployeeVisaChangeController}.php`
  - `routes/web.php`, `routes/console.php` (read-only `visa:legacy-open-changes`)
  - `resources/views/mail/finance.blade.php`
  - D-255 fixture adaptations (round 2): `tests/Feature/{VisaChangeRequestsTest,VisaChangeProposalHttpTest,VisaChangeReviewHttpTest,FinanceAlertsTest,FinanceDeliveryTest,FinanceManualRetryTest}.php`
  - `resources/views/visa/{reviews/show,reviews/_select,reviews/_rounds,reviews/_value,changes/show,changes/_files,changes/_comparison,changes/_value,requests/show,requests/correction,requests/change}.blade.php`
  - `lang/{ar,en}/visa_change.php` and `lang/{ar,en}/finance_mail.php` (one key each)
  - `.github/workflows/mariadb-contract.yml`
- Not touched: JS/CSS, other docs, packages, `tools/ops`.

### Existing tests changed (contract adaptations, documented)

- `tests/Unit/VisaReviewViewsTest.php`: the "attachments not correctable" assertion became "the file set is returnable (`value="attachments"`) and metadata-only rows render no keep control".
- `tests/Feature/VisaEntryCorrectionTest.php` (`invalidReturns`): the `attachments` case became `attachment_ids_snapshot`, which is still an unknown field. All other cases are unchanged.
- `tests/Feature/VisaInitialApprovalTest.php`: "an open change request blocks approval" became "a change cannot be proposed before the initial approval (`review`), and the request stays approvable".

## Migrations, CI and config

- Migrations go from 43 to **45**. The domain table count gains one: `visa_attachment_test_releases`.
- `000044` only widens the context CHECK to `approved|proposed`. Its down step refuses while any non-approved row exists, then restores the old CHECK.
- `000045` creates the release table:
  - FKs to the attachment and the user, plus a composite `(visa_request_id, visa_attachment_id) → visa_attachments (visa_request_id, id)` so a release can only name a file of its own request; all RESTRICT;
  - unique per attachment;
  - lowercase-hex sha CHECK.
  - Its down step refuses when the table is populated.
- CI (`mariadb-contract.yml`):
  - Every existing first `migrate:rollback --step=N` became N+2. The secondary `--step=1` inside the status-history block is unchanged.
  - Every post-recreate `migrations` count went from 43 to 45. Post-rollback absolute counts are unchanged.
  - Added a strict gate `VisaBasicFilesSchemaTest|VisaBasicFilesTest`.
  - Added an isolated `--step=2` rollback check: table absent, CHECK without `proposed`, 43 migrations, then recreate to 45 and run the schema test.
  - The full reset now also checks the release table is gone, and the recreation list includes both new tests.
  - No old gate was removed.
- Staging enablement (not executed):
  1. Set `VISA_UNSCANNED_TEST_RELEASE=true` only in the Staging environment, with `APP_ENV=staging`.
  2. Run `php artisan migrate --force`, then `php artisan config:cache`.
  3. Production must keep `APP_ENV=production`. The flag is ignored there anyway.
  4. The head sets the request and approved_change finance recipients in the existing settings.

