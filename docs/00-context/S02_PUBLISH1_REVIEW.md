# S-02-PUBLISH1: assembled staging release

Owner approved upload and domain entry change under D-239. Base41a4edf;
includes previously source-reviewed UI4 and ORG1a/b, not ORG1c/d.
Root redirects to existing login preserving ar/en, with no-store; existing
OwnerLoginController validates any session before dashboard redirect.
No schema/credential/env changes. Isolated MariaDB workflow must include
OwnerDepartmentsTest and OwnerAccountsTest before and after full reset.

Claude delta review: routing, FoundationTest, OwnerLoginHttpTest, workflow filter,
and assembled working-tree integration. Review security/correctness, do not edit.
Previous reviews: UI4 ACCEPT; ORG1a/b ACCEPT in session81ba971b after fixes.
Local and CI results to be recorded before immutable artifact transfer.
Upload-only key requires separate trusted cPanel upgrade preserving shared.env.

2026-10-04 Claude delta review ACCEPT/no must-fix in session81ba971b.
Local full suite899 tests:394 passed/505 environment skips/1978 assertions;
Pint and diff pass. SSH pinned probe protocol2/upload-only/ready/PHP8.4.26.
No browser cPanel terminal confirmed; Chrome connector header-policy lookup failed.
CI and actual upload/switch remain pending, not inferred from local acceptance.

First MariaDB run37154762461 exercised488 tests/7272 assertions: two existing
auth HTTP regressions found missing actual account code on UI4 homepage.
Restore escaped code beside greeting; do not remove assertions. New organization
tests had no failures. Live CSS header max-age604800 requires content-hash query
version in runtime and preview layout; add corresponding rendering coverage.
Revised independent delta review and complete CI required before upload.

Claude targeted follow-up ACCEPT/no must-fix; local899 tests/394 passed/
505 environment skips/1981 assertions,150 rendering tests/952 assertions pass;
Pint/diff pass. PR35, first515a7db artifact explicitly not approved for upload.

Final CI acceptance: ea4230e24207640a5e7eb252a70fde8972a2c38b, eight successful
checks; isolated MariaDB37155159010/job111296937876 passed488 tests/7276
assertions before and after recreation. PR35 merged as baa0b0d10ea476d0fb43822469d03234fb5ee051.
Immutable push artifact11285431234, bundle8248104 bytes,
SHA256874c1cfb331f2009a46d9ce4a3753024e65cb527947aed18926a564d2ddbb2d1.
Upload-only gate receipt received-not-activated. Trusted cPanel activation
initially refused duplicate MAIL_MAILER and CRM_STAGING_IDENTITY_HTTP entries.
No initial switch/consume at this guard. Removed only earlier duplicates after
comparing parsed effective configuration maps, under private0600 owner-owned
regular-file checks; saved private backup. No secrets printed or changed.
Trusted upgrade then passed and published
ea4230e24207-d1ac22d34452a382bfb2eb3d49e73a19, preserving
bf7ec510b7ca-fbddf1d241164286bd499add0c4e2ce6 as previous release.
Public smoke: root302/no-store to login(ar), login/up200, preview404,
.env403; unauthenticated Owner/departments/accounts302 to login.
Chrome root navigation confirms actual login, not Foundation. Authenticated
Owner UI smoke requires human sign-in and remains pending. No real staff
account created. ORG1c/d and operational metrics are not shipped in this slice.

Authenticated browser smoke subsequently completed after human Owner sign-in:
actual greeting/OWN-0001, new sidebar/icons/language/bell, department empty list
and creation form, team-account empty page, English account headings. Domain
root with valid session reached /owner?lang=ar. Saved actual staging screenshot
publish1-live-owner.jpg outside repository. No real test rows or credentials
created. This supersedes the pending authenticated-smoke checkpoint above.
