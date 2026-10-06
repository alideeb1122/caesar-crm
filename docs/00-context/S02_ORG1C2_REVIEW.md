# ORG1c-2 staff email verification

Base: 043a33c, accepted restricted password runtime92432e9. Claude plan: b5aba531-8f05-4e33-899e-cfb111f75e2d. Codex implements; Claude independently reviews.

Decisions: D-238/D-241 Owner-only TOTP and no staff recovery codes; D-242 staff email limits and visible explanation. Existing schema is reused; no migrations or live accounts in development.

## 2a request/consume

Shared RecoveryEmailChallenges stores existing Owner SQL without predicate/proof changes. StaffEmailVerification uses a distinct event type so Owner delivery cannot cancel staff events. Staff proof is checked under user lock, and refreshed only for verification with the original deadline. Request/consume cannot activate accounts or create operational sessions.

Acceptance: real MariaDB throttle boundaries, cancellation, rollback, proof/eligibility invalidation, single use and cross-user/event isolation; all Owner regressions unchanged. No SMTP or HTTP yet. Delivery extraction and HTTP are separately reviewed follow-on slices before publishing.

Verification and review: pending. Staging unchanged.
# 2026-10-06 review checkpoint

Claude 2402f292 requested missing postcommit proof-expiry/security-mutation tests (M1); Codex added both. Targeted Claude a9471da9 ACCEPT: no remaining production defect identified, review is not database acceptance. Local full PHPUnit: 968 total, 401 passed, 567 MariaDB skipped, 2172 assertions. Strict MariaDB before/after reset pending CI; do not publish partial 2a.

Fresh authenticated cPanel check: File Usage146902/200000 (73.45%). Server current release2b786066f67e-2a11dafdb218d5aa2d7b50676213c365; previousea4230e24207-d1ac22d34452a382bfb2eb3d49e73a19 retained. staging90M, private deploy106M. Physical df inode availability is not account quota. No deletion or live data change performed.

