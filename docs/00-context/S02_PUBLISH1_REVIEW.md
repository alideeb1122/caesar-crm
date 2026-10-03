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
