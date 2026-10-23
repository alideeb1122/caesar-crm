# V-BASIC1 — Claude implementation handoff (initial approval → request finance notice)

Codex final addendum2026-10-23: accepted exact83b3bf9 after GeneralCI40017091744/MariaDB40017091860 SUCCESS,8DBcases432initial/430full. Codex fixed the remaining request producer store call to its 4-argument contract, race monitoring to same-user PROCESSLIST, and the new worker test's time-advance ordering before session expiry. No existing assertions weakened. The final integration test below now covers the real initial->approved_change link; the earlier risk text is historical. Pre-initial-approval compatibility remains open, as do D254 and file intake. Canonical evidence: S03_VISA_INITIAL_APPROVAL.md. All paths released, no hosting or full-basic closure.

Phase: implementation released for Codex review. Base c037697 + Codex D254/D255 docs. Decisions: D-253, D-255 (D-254 not part of this slice).

## Changed paths (Claude)

- New `app/Visa/VisaInitialApproval.php` — the domain command.
- `app/Http/Controllers/VisaReviewController.php` — `approve` added to `COMMANDS` (the existing route `whereIn` picks it up, so `routes/web.php` is unchanged). It reuses the same page/old/refused/uncertain transport. No new controller.
- `app/Visa/HeadVisaReviews.php` — `detail()` adds `request_notice` (record_version, status, created_at). It never exposes recipients, payload or errors.
- `app/Finance/FinanceNotifications.php` — `SENDABLE = ['request','approved_change']`, new `request()` producer, plus shared `recipients()` and `store(record, payload, recipients, files)`. `store` derives event, version and time from the payload and holds the unchanged previous-notice lookup. The approved_change payload and its queries are unchanged.
- `app/Finance/{FinanceMessage,FinanceDelivery,FinanceManualRetry,FinanceDeliveryReads,FinanceAlerts}.php` — `approved_change`-only checks become `FinanceNotifications::SENDABLE`. `FinanceMessage::render` renders the request event: no `changes`, its own subject/title/intro, and a single version row. administrative_correction and void are still refused.
- `resources/views/visa/reviews/show.blade.php` — the approve form in the `return` stage, and a status banner when the version is locked and a request notice exists.
- `resources/views/mail/finance.blade.php` — intro passed in, and the changes section only for approved_change.
- `lang/{ar,en}/finance_mail.php` — new `request.*` keys only. New `lang/{ar,en}/visa_initial_approval.php`.
- New `tests/Feature/VisaInitialApprovalTest.php` — 7 methods: service, HTTP, two-process race, real worker/retry/alerts.
- `.github/workflows/mariadb-contract.yml` — two additive `--filter='VisaInitialApprovalTest'` commands: the initial block after FinanceAlertsTest, and the full re-creation block after FinanceAlertsTest. No other change.

## Transaction, replay and snapshot

All of this runs in one `HeadVisaAccess::asHead` transaction, in this order:

1. Users and department locks.
2. Request `FOR UPDATE` and the department scope check.
3. Ledger `command_attempts` (`visa_request.initial_approval`, scope `visa_request:{id}`) `FOR UPDATE`. A matching key with the same hash replays the original `{public_id, version, finance_notification_id}` from the ledger's result notification, even after the lock or a later version. A different hash is refused with `idempotency_key`.
4. `expected_version` against current_version (refused as `expected_version`).
5. Version `FOR UPDATE`. It must exist (missing raises RuntimeException), and the request must be submitted and unlocked (`review`).
6. Guard `FOR UPDATE`: an entry or change guard is refused (`review`).
7. D-163 readiness, the same rule as entry correction, with a shared lock on files (`attachments`).
8. Insert the processing ledger row.
9. Update the version: only `approved_by_user_id`, `approved_at` and `locked_at` are set, to the head and the same DB `now`.
10. `FinanceNotifications::request()`. It re-validates that the version is current, locked now by this actor, and that the request has no earlier notice. It then reads the request routes with a shared lock (none raises `finance_recipients`) and the files (D-163). It inserts the event `visa_request:{id}:v{n}:request` with previous null, plus recipient and file snapshots.
11. Write the audit row `visa_request.initially_approved`.
12. Complete the ledger row.

The snapshot, travelers, attachment IDs, source and status are untouched, and no transition row is written. Any failure rolls all of it back, and SMTP never runs here.

## Results (honest)

- `php -l` and Pint `--test` pass on the touched PHP files.
- `phpunit --filter VisaInitialApprovalTest`: 7 tests, **7 skipped locally (no MariaDB)**. This is not acceptance. These tests have not yet run against a real database.
- An earlier related filter run (170 tests) gave 33 non-DB passes and 137 skips. Not re-run after the closing fixes.
- Not run by Claude: the full suite, Node, Blade cache diff, actual CI. Codex owns these.

## Closing fixes (Codex review round)

1. `store` reduced to 4 args. The previous lookup moved inside it, and the payload is byte-identical for approved_change.
2. The banner time now comes from the request notice's `created_at`, never the current version's `locked_at`. Regression: the HTTP test inserts a later locked version 2 with a +2 day timestamp. The banner still shows the original notice date, and the frozen notice row is unchanged. This later version is a fixture (direct insert), see risk 1.
3. Copy changed to "approved by the department head; finance delivery is tracked separately", with the real notice status shown. The test checks that a queued page does not show the delivered wording.
4. The pending fixture is now created before `refused()`.
5. The worker clock passes the exact `UNIX_TIMESTAMP(NOW(6))` string. The race waits for 2 `INNODB_TRX` `LOCK WAIT` rows instead of a sleep. try/finally rolls back and stops both processes on every path.

## Risks / questions for Codex and the user

1. **D-255 conflict. The first half is resolved by the integration delta below. The pre-approval half remains: a change approved before initial approval still blocks initial approval.** `VisaChangeRequests::command()` (around line 278) refuses every change command when the current version is locked. After initial approval, change requests are therefore impossible today, which contradicts "after approval changes only via existing change requests". The reverse path also exists: a change approved before initial approval locks the version, after which initial approval is refused and no request notice is ever produced. Claude did not touch VisaChangeRequests because it is outside the registered paths. An owner or Codex decision and a separate slice are needed. For the same reason, "approved_change links the previous request notice" is covered only by code reading. The lookup is unchanged and naturally includes the request notice, but no real-service test covers it.
2. The `INNODB_TRX` read needs the PROCESS privilege for the CI DB user. If CI lacks it, the race test fails loudly rather than passing falsely.
3. The audit failure test and the uncertain-503 test use a temporary trigger and an afterCommit injection, the same as the accepted tests.
4. The approve button uses the existing `circle-check` icon, because `tabler-send` is not in the curated icons.css.
5. Codex owns the old-test adjustments it listed: FinanceDeliveryTest/FinanceManualRetryTest unsupported fixtures from request to void, and the VisaReviewViews fixture keys. Claude did not edit them.

## Integration delta: change requests after the initial lock

This fixes risk 1 above for the D-255 path. Owned paths: `app/Visa/VisaChangeRequests.php`, `app/Visa/VisaChangeReviews.php`, new `app/Visa/VisaChangeEligibility.php`, and the new test.

- `VisaChangeEligibility::initiallyLocked(requestId, version, lockedAt)` is a narrow rule with two consumers. A locked version qualifies only when the same request has a `finance_notifications` row with `event_type = request`, `record_version` equal to that version, and `created_at` exactly equal to its `locked_at`. The proof comes only from server rows.
- `VisaChangeRequests::command()` keeps its existing check order (request row lock, then ledger replay first). A non-null `locked_at` still refuses with `review` / `not_editable`, unless the version passes `initiallyLocked`.
  - Unlocked versions behave exactly as before.
  - Versions locked by an approved change, or any other lock, stay refused. D-152 is therefore terminal after the first approved change.
  - Nothing clears `locked_at` or rewrites a snapshot or notice.
- `VisaChangeReviews::read()` sets the `locked` hint with the same rule, so the existing employee change form opens after the initial lock. No controller or view was changed.
- New test `test_the_initial_lock_opens_one_operational_change_whose_approval_links_the_request_notice_and_then_locks`. It uses real services:
  - A fixture lock without a request notice stays closed: the hint says locked and propose is refused with no writes.
  - Initial approval of v1, then the employee hint is open, then propose `status=issued`, claim and accept.
  - v1 and the frozen request notice are unchanged.
  - v2 is a locked `change_proposal`, and its approved_change notice has `previous_notification_id` equal to the request notice.
  - The request is `issued`, current version 2.
  - Replaying the original initial key returns v1 and the original notice ID.
  - The hint says locked again, and a further propose on v2 is refused with no writes.
- Results: `php -l` and Pint pass on the 4 touched files. `--filter VisaInitialApprovalTest`: 8 tests, **8 skipped locally (no MariaDB)**, so not acceptance. Codex runs the full gates and CI.
- Note: the eligibility read takes no extra lock. It runs under the request row lock, and the request notice is only created under that same lock.

## Not in this slice

The D-254 staging release of unscanned test files, correction-file uploads, any change to scanner policy, hosting, real SMTP, and the change-request and initial-approval interplay above. This is no claim that the full visa cycle, readiness or hosting is complete.

**ALL PATHS RELEASED by Claude.**
