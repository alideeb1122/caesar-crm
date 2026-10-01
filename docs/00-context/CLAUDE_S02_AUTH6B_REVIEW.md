# S-02-AUTH6b: First Owner TOTP enrollment service

Closure: Claude closed B1/T1/T2/T3 on d6ed3e3, then accepted expiry/clock followup 4915280 without blocker. All final-head push/PR checks green, secret scan exact RFC-vector fingerprint only. MariaDB 10.11 CI 36917936400 proved 198 tests / 3619 assertions before and after full reset, 33 / 371 after isolated TOTP rollback, no skips. #22 merged main c54a153. Service accepted; not a full login. Historical candidate notes below are superseded by this closure.

2026-10-01. Codex implements, Claude plans/reviews. Base f4277c8 (UI2 pending CI; no UI overlap). Approved plan: CLAUDE_S02_AUTH6_REVIEW.md, D-229/D-230.

Scope: composer.json/lock minimal Google2FA dependency; app/Identity/FirstOwnerTotp.php; validated enrollment deadline accessor in FirstOwnerOnboarding; lang/ar/en/totp.php; algorithm unit tests and isolated MariaDB FirstOwnerTotpTest; MariaDB workflow filter; task/state/verification/changelog and this reference.

Acceptance: permanent password plus verified email plus current server-side onboarding proof under user lock; credential lock next; encrypted pending secret tied to original proof deadline; explicit restart preserves failed attempts; current +/-1 30-second steps with replay prevention; 5 failed codes lock 15 minutes, failed attempts commit; 10 high-entropy hash-only recovery codes; protected reissue requires fresh password verification and unused TOTP, revokes prior set without changing secret; version-specific acknowledgement prevents stale confirmation. Test actual library RFC vectors, state/expiry/failure paths, MariaDB atomic rollback and competing operations. No secret logging/session persistence or external QR service.

No HTTP routes, active-account/full-session transition, recovery login, real SMTP, bootstrap enablement, deployment or live DB. These are subsequent cards, not evidence from this service. Claude code review and real MariaDB CI required before merge.

Implementation candidate: Google2FA 9.1.0 and constant_time_encoding 3.1.3 only (no unrelated updates); actual newer-key API receives a step counter and initial -1, not null (null returns boolean). Unit suite registered in phpunit.xml so RFC tests run in CI. Local full tests: 388 total, 187 pass, 201 skips, 861 assertions; Pint and Composer strict validate passed. Nine real persistence tests await MariaDB CI. Review/CI pending; no claim of complete login.
