# S-01-D3 — Staging deployment contract for technical review

Status: proposed implementation contract; not yet implemented or activated.

## Technical selection for D3a — 2026-09-29

D-223 now authorizes continuing Staging under the existing account with the disclosed shared-UID risk. This does not authorize placing the key on GitHub.

Codex selected a bounded ZIP/libzip reader for the artifact slice instead of implementing the reviewer's proposed custom ustar parser. The ustar proposal was not an approved owner decision; archive format is an implementation detail within the already-authorized deployment scope, not a change to business rules, hosting, privacy or cost. This technical selection is recorded here rather than inventing an owner approval for ZIP.

Reason: zip was observed in the target hosting discovery, the local extension is available and can be loaded per invocation, and libzip supports metadata inspection and bounded streaming without an archive parser written from scratch. Cost: the future installer must verify the actual target API; compression requires both declared/actual byte caps and integrity checks. Accept only explicitly Unix regular-file entries; builders on any OS must set these attributes. No extractTo or external tar parsing. This is not authorization to activate the server gate before review and Linux CI.

Only D3a local extraction is implemented so far. SHA256 and reviewed-source provenance must be checked before libzip opens the archive; its central directory allocation precedes the entry cap and can consume native memory. Filename exclusions are not a full secrets scanner. Builder/transport/switch/rollback remain separate slices.

Activation must set explicit permissions appropriate for the observed web/static handler rather than blindly reusing scratch 0700/0600. Release completeness must be proven by a last-written marker and directory durability/reverification, never by the scratch directory existing. Published lang/ files will require an explicit allowlist/test addition when they exist; do not add speculative roots now.
Owner: Codex. Reviewer: Claude, read-only.
Base: a107a224b930096d4dba4269056ac341d83f89ef, D1/D2 tooling only.
Source of acceptance: ../01-planning/S01_ACCEPTANCE_CRITERIA.md and D-030.

## Verified constraints

- Dedicated local private SSH key; server entry has restrict and a forced PHP command.
- Only crm-staging-probe currently allowed. Live success: PHP 8.4.25, required extensions present. Arbitrary command, shell and SFTP denied.
- Host key pinned from authenticated cPanel loopback scan; never bypass host checks.
- Account caesar is shared with old apps. Forced command is not OS isolation; old apps and databases remain outside scope.
- Staging document root /home/caesar/caesar-crm-staging/public. Existing directory contains cPanel PHP 8.4 .htaccess, .well-known, cgi-bin. Preserve these, never delete/overwrite blindly.
- MariaDB caesar_crm_staging created; dedicated user's exact name/secret and connectivity not yet verified. No domain migrations.
- rsync/tar/git and explicit /usr/local/bin/ea-php84 exist. rrsync not in PATH; do not assume absent everywhere.
- Owner wants automated app-file upload, not manual file-manager work. One-time trusted terminal setup is acceptable; never cPanel unrestricted Authorize.

## Proposed minimal approach to challenge

Need a fixed, narrowly allowed deploy command under the existing key. No client-supplied shell or arbitrary target paths. Bundle is produced from an exact reviewed Git commit after CI, excluding .env, credentials, logs, docs/tests and local runtime state. Composer production dependencies must match composer.lock and PHP 8.4; no new general deployment framework unless demonstrably simpler.

Candidate A: client streams a bounded artifact to fixed private inbox; server verifies size/hash and safe entries, stages an immutable release, shares private .env/storage, checks Laravel config/health, then switches one fixed public entry atomically; retained prior release for rollback. Installer changes must compare expected old gate hash and preserve restricted key entry.

Candidate B: installed official rrsync, if available and verified, limits rsync to a staging inbox plus a separate fixed deploy command. Evaluate complexity/arguments/path escapes rather than inventing general shell parsing.

Do not commit to a custom archive extractor without comparing safer existing tooling. Archive traversal, symlinks, hardlinks, devices, compression bombs, duplicate entries, disk quota and stalled input must fail closed. Existing cPanel public directory cannot simply be renamed away without proving implications for PHP handler, ACME and document root. If a stable public front controller pointing into a releases/current link is materially simpler, evaluate that against truly atomic assets/views/version consistency and cache behavior.

No production, schema changes, mail, real personal data or uploads to scanners. Runtime secrets stay local/server-private, never in bundles/logs. Before first activation DB username/secret must be supplied through a private channel and validated against this database only.

## Reviewer deliverable

Choose one specific smallest maintainable design for this hosting. Identify blockers requiring owner/hosting input, checks that Codex can safely run, exact rollout increments, how gate update can be authorized without granting unrestricted access, and how atomic switch/rollback preserve cPanel and ACME. Separate implemented/live evidence from proposals. Do not implement, run commands, commit, push or edit any file.

## Planned evidence

Real filesystem/process tests; security cases data-driven; no internal mocks or weakened prior tests. Linux PHP 8.4 CI before installer handoff. Independent review before live activation. Live test broken artifact leaves previous version, rollback returns prior commit, HTTP /up and no public .env/log/source exposure. Do not claim S-01 complete before these pass.
