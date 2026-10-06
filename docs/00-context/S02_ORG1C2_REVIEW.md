# ORG1c-2 staff email verification

## 2c final candidate

2b95d0e5804102901b97bf62712827a5ebf3f352ac passed all four workflows; strict PR MariaDB37439490067 and push37439484390 succeeded. 2c adds bounded staff HTTP email request/verify, existing token-fragment script, shared busy buttons and mail SVG, escaped bilingual copy and persisted verified/pending-activation progress. No SMTP in HTTP, activation/business session/TOTP or Owner policy change. Claude d0ac23be independent review found only M1 test comment/assertion; corrected immediate same-browser proof survival after Owner denial, targeted72e0f70f ACCEPT. Local full992 total405 passed587 MariaDB skips2218 assertions before M1, Pint/diff pass; final strict CI still required. New HTTP tests run on real MariaDB with external SMTP fake only. Staging not yet published.

Base: 043a33c, accepted restricted password runtime92432e9. Claude plan: b5aba531-8f05-4e33-899e-cfb111f75e2d. Codex implements; Claude independently reviews.

Decisions: D-238/D-241 Owner-only TOTP and no staff recovery codes; D-242 staff email limits and visible explanation. Existing schema is reused; no migrations or live accounts in development.

## 2a request/consume

Shared RecoveryEmailChallenges stores existing Owner SQL without predicate/proof changes. StaffEmailVerification uses a distinct event type so Owner delivery cannot cancel staff events. Staff proof is checked under user lock, and refreshed only for verification with the original deadline. Request/consume cannot activate accounts or create operational sessions.

Acceptance: real MariaDB throttle boundaries, cancellation, rollback, proof/eligibility invalidation, single use and cross-user/event isolation; all Owner regressions unchanged. No SMTP or HTTP yet. Delivery extraction and HTTP are separately reviewed follow-on slices before publishing.

Verification and review: pending. Staging unchanged.
# 2026-10-06 review checkpoint

2a immutable ca4e394 strict MariaDB run37438551928/job112186309950 completed successfully: staff24/331 and unchanged baseline535/8273 before/after full rollback/recreation. 2b shared delivery/Owner and staff wrappers + command implemented; Claude9a9aac1c ACCEPT no must-fix. Codex compared mechanical extraction against git ca4e394, no semantic engine changes beyond parameterized event/eligibility/link; Owner tests unchanged. Local982 total401 passed581 skips2172 assertions, Pint pass. Strict2b CI pending; no real mail/live changes, no HTTP or activation yet.

Claude 2402f292 requested missing postcommit proof-expiry/security-mutation tests (M1); Codex added both. Targeted Claude a9471da9 ACCEPT: no remaining production defect identified, review is not database acceptance. Local full PHPUnit: 968 total, 401 passed, 567 MariaDB skipped, 2172 assertions. Strict MariaDB before/after reset pending CI; do not publish partial 2a.

Fresh authenticated cPanel check: File Usage146902/200000 (73.45%). Server current release2b786066f67e-2a11dafdb218d5aa2d7b50676213c365; previousea4230e24207-d1ac22d34452a382bfb2eb3d49e73a19 retained. staging90M, private deploy106M. Physical df inode availability is not account quota. No deletion or live data change performed.

