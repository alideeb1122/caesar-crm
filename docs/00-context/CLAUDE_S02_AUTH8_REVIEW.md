# S-02-AUTH8 — authenticated session foundation

## Card and scope

2026-10-02. User authorizes completing login to move to departments. Codex implements/tests; Claude plans/reviews. Base main 7d0af0a; branch feature/s02-authenticated-sessions. AUTH7 merged #23; live bootstrap/email/deployment remain closed. No legacy system changes.

Sources: DECISIONS D-038, D-128, D-133, D-134, D-171, D-180; data-model/01-identity-organization-access.md user_sessions. Two active sessions; reject third without eviction; idle 3600s, absolute 43200s; warning at idle remaining 300s. No raw session/device tokens in DB. Security changes revoke all. Roles fixed, not a dynamic permission builder.

First acceptance slice AUTH8a: MariaDB user_sessions schema, safe rollback, tests and CI coverage. Following AUTH8b service/login wiring must be separately reviewed before granting access. Schema itself grants no authentication. Plan must resolve exact field semantics and concurrency before code. Allowed paths: database/migrations/2026_10_02_000011_create_user_sessions_table.php; tests/Feature/UserSessionsSchemaTest.php; .github/workflows/mariadb-contract.yml; docs/02-architecture/data-model/01-identity-organization-access.md; this card and PROJECT_STATE/TASK_BOARD/CHANGELOG/VERIFICATION. Further service/controller paths require explicit card update before code.

Acceptance: real MariaDB FK/hash uniqueness/temporal/revocation constraints, populated rollback refusal without data loss, recreation and full-reset checks. Active-count and security-fingerprint enforcement are service responsibilities, not fake DDL guarantees. No local MariaDB skip presented as evidence. Claude and final-head CI before merge.

Claude plan accepted for AUTH8a: CHAR(64) ascii_bin hashes (session unique, device nonunique for history), two RESTRICT user FKs, DATETIME(6) UTC chronology and upper ceilings, active lookup index, populated rollback refusal. Revocation uses approved trigger reasons; self/logout must explicitly require a non-null actor equal to user (SQL NULL must not bypass CHECK). Count/device limits and immediate security revocation remain AUTH8b service rules; no DDL claim of enforcement. Device re-login semantics stay open for AUTH8b, not silently decided.

Implementation candidate6069775, PR #24: migration000011, UserSessionsSchemaTest and MariaDB filter/isolated rollback/recreation; existing cumulative rollback steps incremented one for new newest migration. Tests cover hash/chronology/null/actor invalid states, uniqueness even after revocation and across users, same-device history, FK deletion rejection, populated rollback refusal without transaction commit. No service/Auth/controller/runtime account activation. Local450/207pass/243skip/942assertions, Pint/diff pass; 27 new tests skipped locally, real CI and Claude review pending. Main DATA_MODEL summary index lacks id; left untouched because outside this slice, detailed model is authoritative.
