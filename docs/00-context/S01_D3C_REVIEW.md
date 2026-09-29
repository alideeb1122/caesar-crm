# S-01-D3c — production artifact builder

Status: accepted for builder code/review/Linux CI only at source145e4f3. No deployment.
Owner: Codex. Reviewer: Claude, read-only.
Base: `ff1defce44035eb41fe9669c4d9c458d0f6bf052`.
Review scope: new ReleaseBuilder.php, build-bundle.php, build-release.sh, ReleaseBuilderTest.php and bundle job in ci.yml. Existing dirty planning files are not implementation changes.

## Authority

[D3 contract](S01_D3_PLAN.md), [S-01 acceptance](../01-planning/S01_ACCEPTANCE_CRITERIA.md), D-030 and D-223 in [decisions](DECISIONS.md). This implements artifact creation only. No server/key/gate changes, environment secrets, database connection, migrations, activation or rollback. S-01 stays open.

## Contract and usage

On Linux with Git, Bash, coreutils, PHP 8.4 with zip and Composer 2:

```bash
bash tools/deploy/build-release.sh /path/to/local/checkout FULL_40_CHARACTER_COMMIT /path/to/new-output
```

The script clones committed objects to a fresh temporary directory with hooks disabled, checks out the exact full lowercase SHA, validates Composer metadata, installs locked production dependencies with no scripts/plugins, then packages fixed runtime roots. It never copies the caller's ignored env/vendor/cache or uncommitted changes. The lower-level PHP CLI packages a prepared tree and accepts a supplied SHA; **it does not establish Git provenance on its own**. Use the shell entry point for provenance.

ReleaseBuilder verifies installed package names/versions against production lock entries and requires Composer's dev=false metadata. No signature or tamper resistance against the same build UID is implied. libzip creates regular Unix entries; D3a reads/extracts the complete result before a manifest can be written. Root env, storage, tooling, docs/tests/Git are outside the selection; bootstrap/cache is omitted. Unsafe nested runtime names/types fail the whole build rather than silently removing them. Filename checks are not content secret scanning.

Output contains only bundle.zip and manifest.json (source SHA, lock hash, bundle SHA256 and bytes). A failed build is incomplete and must never be uploaded/activated; existing output is refused. Internal verification scratch is discarded with the temporary clone. No byte-for-byte reproducibility claim: dependency archives/zip timestamps can vary. No completeness marker for server activation is implemented here.

CI builds only after both test and secret jobs pass, using github.sha: push commit on push, tested synthetic merge commit on pull_request, **not automatically an owner-approved deployment source**. It proves dirty tracked/untracked/env files are excluded, then saves just the two deliverables for three days. Upload action v7.0.0 resolves to bbbca2ddaa5d8feaa63e36b76fdaad77386f024f (verified from official git refs); [official action inputs](https://github.com/actions/upload-artifact/tree/bbbca2ddaa5d8feaa63e36b76fdaad77386f024f) define retention and paths. No deployment credentials or SSH private key in CI.

## Verification

- Local PHP 8.5.6 with per-command zip extension: after review fixes9 passed/2 Linux skips/19 assertions; final full84 passed/10 platform skips/303 assertions. Pint, Bash syntax and git diff --check passed.
- Actual fresh production Composer tree smoke: 76 production packages from ff1defc; ZIP8099857bytes fully read/extracted, hash3a04dfb2a9012e1f0970d46d16d490e756cabf87878b5ed449cafd2606081565. Local lower-level packaging used PHP8.5.6; the Linux shell entry now explicitly requires PHP8.4. Initial Windows-backslash invocation failed canonical-parent validation with no manifest; forward-slash canonical invocation passed, no extractor rule weakened.
- Linux PHP8.4 source145e4f3a4f4e1be910ebb976741964a21708acbb: push36548135419 and PR36548140323 completed success, all three jobs. Full90passed/4old FoundationTest warnings/338assertions, no skips; missing-lock Bash/clone and source-symlink cases executed. Bundle job109339600979 proved fresh clone from shallow checkout, working-tree contamination exclusion, complete D3a roundtrip and upload.
- Push artifact11023651477: crm-release-push-145e4f3a4f4e1be910ebb976741964a21708acbb, outer artifact8099259bytes, available in [verified run](https://github.com/alideeb1122/caesar-crm/actions/runs/36548135419). PR artifact uses tested synthetic merge13ed2f7ebd25488aa823f074bdbc7d8a38eb7667 and is distinctly named; do not deploy it as an approved push source. Logs confirmed exact source and successful artifact finalization. These are GitHub artifacts, not server uploads.
- Claude sessionc3573545-8ecc-4472-978a-776ed9636817 completed initial and targeted reviews read-only; readOnlyViolation=false in both. [Raw reports](S01_D3C_REVIEW_RAW.md). I1/I2 closed, optional items accepted; Linux CI still required. No further source rereview unless failures/code changes.
- Windows real-vendor smoke contained6505entries /28033651expanded bytes. This lower-level PHP8.5 smoke is not the required Linux/PHP8.4 artifact acceptance proof.

## Review disposition

- I1: fresh checked-out tree must have composer.lock before install; missing-lock real Git/clone/Bash test added for Linux, so install cannot silently resolve a new lock. I2: copy bundle first with failure stopping the script, then copy manifest last; never multi-source cp.
- O1: explicit missing metadata RuntimeException and data-driven tests. O2: lower-level manifest written to .tmp then renamed only after complete write/chmod. O3: partial ZIP/diagnostic masking remains a failed output without manifest, not an activation concern.
- O4: builder tooling comes from the caller's trusted working tree, while application/dependencies come from the exact committed source. No signature or isolated build-UID claim. O5: artifact name now includes push/pull_request event. O6: shell entry requires PHP8.4; manifest records PHP version. Composer2 prerequisite is configured by CI, not version-attested in manifest. O7: lower-level CLI requires canonical forward-slash paths; Linux shell normalizes them. It is not the Windows deployment entry point.
- CI/first transport must still measure real package size/transfer; D3b's existing64MiB/120second assumptions are not declared live-verified. No activation before protected flock recovery and request hash recheck.

## Review focus

Provenance/working-tree isolation, locked no-dev dependencies, archive contract compatibility, failure paths/no overwrite, safe temporary cleanup, workflow secret scope and exact tested SHA. Review source without executing or editing; distinguish code defects from later server activation obligations (protected flock recovery, request rehash before ZIP, private env/storage, permissions, atomic current/previous and live rollback).
