I found no blockers, but two Important defects should be fixed before acceptance. I read the source without running it, running tests or editing anything. The Codex test counts you quoted are Codex's evidence, not mine, and Linux CI and the production smoke build are still pending.

**Reviewed:** `S01_D3C_REVIEW.md`, `ReleaseBuilder.php`, `build-bundle.php`, `build-release.sh`, `ReleaseBuilderTest.php`, and the `bundle` job in `ci.yml`. For contract compatibility I also read the D3a `ReleaseBundle.php` and `check-bundle.php`, plus `composer.json` and line 33 of `S01_D3_PLAN.md`.

## Blockers
None.

## Important

**I-1. A commit with no `composer.lock` would pass as a "locked" build** — `tools/deploy/build-release.sh:26-28`
- If the commit has no lock file, `composer install` resolves the latest versions and writes a new lock.
- `git diff --exit-code -- composer.lock` doesn't report untracked files, so this passes.
- `ReleaseBuilder::validateProductionDependencies` (`ReleaseBuilder.php:28-35`) then checks the installed packages against that new lock, and they match.
- The manifest would still say `locked-production-no-dev`, which would be false.
- **Smallest fix:** in the subshell, before `composer install`, add `[[ -f composer.lock ]]`. The clone is fresh, so the file can only exist if it was committed. `git cat-file -e "$commit:composer.lock"` works too.
- **Test:** add a CI or shell-level check that a commit without a lock file fails the build.

**I-2. A failed copy can leave a manifest next to a truncated bundle** — `build-release.sh:33`
- When `cp` gets several source files, it keeps going after one fails and only returns non-zero at the end.
- So if copying `bundle.zip` fails partway (for example, disk full), `manifest.json` is still copied into `$output`.
- The script does exit non-zero, and CI won't upload. But a local caller is left with a success manifest beside a bad bundle, which breaks the "no success manifest on failure" contract.
- **Smallest fix:** use two commands, manifest last:
  ```bash
  cp -- "$workspace/artifact/bundle.zip" "$output/"
  cp -- "$workspace/artifact/manifest.json" "$output/"
  ```

## Optional
- **O-1** `ReleaseBuilder.php:28-29`: if `installed.json` or `composer.lock` is missing, `file_get_contents` returns false and `json_decode(false)` throws a `TypeError` under strict types. `build-bundle.php:14` only catches `RuntimeException|JsonException`, so the run ends with an uncaught error (exit 255) and the "Failed output is incomplete" message is never printed. It still fails safely, because this happens before the output directory is created. Fix: add an `is_file` check that throws `RuntimeException`.
- **O-2** `ReleaseBuilder.php:110`: `file_put_contents` writes the manifest in place, so a short write leaves a truncated `manifest.json` in the output (lower-level PHP CLI path only; the shell exits before copying). Fix: write to `manifest.json.tmp`, then `rename`.
- **O-3** `ReleaseBuilder.php:60-63`: when adding a file fails, `finally` → `close()` still writes a partial zip to disk. If `close()` also fails, its error hides the real one. Neither leaves a manifest, so this only affects diagnostics.
- **O-4** `build-release.sh:12,30`: the builder code runs from the caller's working tree, which may have uncommitted changes, not from `$commit`. That's acceptable under the shared build UID trust boundary. It should be stated in the doc, or run from `$workspace/source/tools/deploy/` if you want the builder tied to the commit too.
- **O-5** `ci.yml:133`: the artifact name doesn't show whether it came from a PR merge commit or a push. Suggest adding `${{ github.event_name }}` to the name, or an `event` field to the manifest, so a PR merge bundle isn't mistaken for a deployable one.
- **O-6**: the manifest doesn't record the PHP or Composer version, and nothing checks that the build runs on PHP 8.4, although the plan (`S01_D3_PLAN.md:33`) expects 8.4. A local PHP 8.5 build passes because of `config.platform.php`.
- **O-7** `build-bundle.php:12`: a relative or trailing-slash output path fails in D3a's canonical-parent check (`ReleaseBundle.php:162`) after `bundle.zip` has already been written. It still fails safely; the error is just confusing.

## Behaviours checked and found correct
- **Exact source:**
  - The script clones with hooks disabled, checks out the detached `$commit`, and confirms `rev-parse HEAD` matches.
  - It builds only from the fresh clone, so ignored files like `.env`, `vendor` and caches, and uncommitted changes, can't get in.
  - The CI sentinel step (`ci.yml:115-128`) is a good end-to-end test of this once CI actually runs.
- **Composer:**
  - The install uses `--no-dev --no-scripts --no-plugins --prefer-dist`.
  - `validate --strict` runs first.
  - The builder rejects the tree unless Composer recorded `dev=false` and the installed name/version map exactly equals the lock's production `packages`, so extra dev packages fail.
- **Archive contract:**
  - The zip holds regular 0600 entries, only CM_DEFLATE, and the same root list D3a allows.
  - `bootstrap/cache` is skipped, which D3a also refuses.
  - Symlinks and non-regular files fail the build.
  - Names D3a rejects (`.git`, `.github`, `.env*`, `auth.json`, SSH key names) fail the whole build rather than being dropped silently.
- **Success manifest:** it is written only after D3a has fully extracted and verified the zip. Dependency errors fail before any output exists.
- **Cleanup:** the temp workspace is created with `mktemp` under `umask 077`, and the trap only removes a path matching the expected prefix.
- **Workflow gating:**
  - The bundle job has `needs: [secrets, php]`, so it runs only when both pass.
  - Only `contents: read` is granted, and the checkout uses `persist-credentials: false`.
  - It builds `github.sha`: the synthetic merge commit on pull requests, the pushed commit on push. The review doc says this correctly and doesn't call it a deployment source.
  - Only the two files are uploaded, and no deploy key or SSH material is used.
  - I believe setup-php may put a GitHub token in Composer's home directory; I haven't verified that. If it does, it would never reach the artifact, because the bundle only takes files from the clone.

## What I could not verify (needs real runs)
1. **Linux CI with a shallow checkout:** the `bundle` job checks out with `fetch-depth` 1, so cloning from `$GITHUB_WORKSPACE` goes through the shallow/upload-pack path rather than a plain local copy. By my reading, `git clone` still fetches the detached HEAD (= `github.sha`), but only the CI run proves it, including on pull requests.
2. **Real production vendor tree against D3a's limits:**
   - 12,000 entries, 16 MB per file, 64 MB archive and 256 MB expanded (`ReleaseBundle.php:8-14`).
   - Every name must match the path regex (`:84`) and avoid refused segments (`:109-115`).
   - Laravel 13 plus tinker should fit, but a single odd filename or a source-install `.git` fallback fails the whole build (safely).
3. **Test gaps:**
   - The shell entry point has no local test; the CI step is its only coverage.
   - There's no test that a missing runtime root fails.
   - Nothing tests a missing `installed.json` (O-1) or a commit without a lock file (I-1).

## Accepted limits and later tasks (not D3c defects)
- **Accepted limits:**
  - Nothing is signed. Anything running as the same build user can change the bundle between hashing and upload.
  - The Composer cache is also trusted.
  - The name check is a filename denylist, not a scan of file contents for secrets. Gitleaks only runs in CI, not on local builds.
- **Left for activation:**
  - the fixed SSH command, flock recovery, and re-hashing on receive before unzipping
  - private `.env` and `storage`, and recreating `bootstrap/cache` with `package:discover` and `config:cache`
  - permissions (the zip entries have no exec bit, so `artisan` must be run via `php artisan`)
  - atomic `current`/`previous` switching and live rollback
  - checking that a deployed manifest comes from an owner-approved, CI-tested push commit

## Action for Codex
Fix I-1 and I-2, and optionally O-1 and O-2. Then attach the Linux CI run and the real vendor smoke-build output, including entry count and archive size. Only I-1 and I-2 need a targeted re-review.

## Targeted rereview

Both I-1 and I-2 are closed, and I found no new defects. I read the changes only; I didn't run anything, so the test results are Codex's.

**I-1 (missing `composer.lock`): closed.**
- `build-release.sh:27-30` checks for `composer.lock` in the fresh clone before any Composer command runs. The clone only contains committed files, so if the file is there, it was committed.
- The new Linux test (`ReleaseBuilderTest.php:134-150`) is valid:
  - It commits only `composer.json` to a real Git repository. The `composer.lock` created by `setUp` stays uncommitted, so the test also shows that uncommitted files don't reach the clone.
  - It checks both exit code 78 and the exact error message. That matters because the PHP 8.4 check at `:9` also exits 78, with a different message. So on a local Linux machine with PHP 8.5, the test fails instead of passing by accident.
  - It asserts that no output directory is created.
  - It runs in the CI `php` job on ubuntu-24.04 with PHP 8.4, so the skip affects Windows only.

**I-2 (manifest copied next to a failed bundle): closed.**
- `build-release.sh:38-39` now uses two separate `cp` commands under `set -e`, with the bundle first. If the bundle copy fails, the script stops before the manifest is copied.

**Optional items, all acceptable:**
- **O-1 (missing metadata):** `ReleaseBuilder.php:28-32` checks both metadata files before creating any output, and the tests cover both cases (`:117-132`). One minor gap remains: a file that is valid JSON but has no `packages` key still ends in a `TypeError` rather than a `RuntimeException`. It still fails before any output exists, so it doesn't block acceptance.
- **O-2 (manifest write):** `:116-118` writes the full file to `.tmp`, sets permissions, then renames it within the same directory. If this fails, at most a `.tmp` file is left and there is never a `manifest.json`.
- **O-4 and O-7:** documented at `S01_D3C_REVIEW.md:39`.
- **O-5:** `ci.yml:133` now includes the event name in the artifact name.
- **O-6:** the version check at `:9` requires exactly PHP 8.4, and `:113` records `build_php` in the manifest.
- **Doc nit (optional):** `S01_D3C_REVIEW.md:24` lists the manifest fields but doesn't mention `build_php`.

**Evidence status:**
- The local smoke build you reported (76 packages, 8,099,857 bytes) is well under D3a's limits of 64 MiB per archive and 12,000 entries. It shows the real vendor tree passes D3a's name and type checks.
- It is not acceptance evidence for the artifact itself: it used PHP 8.5.6 and the lower-level PHP CLI, which the shell entry point now refuses.

**Still pending before S-01-D3c can be accepted:**
1. A Linux CI run with PHP 8.4 covering:
   - the new lock test and the symlink test;
   - the shell build from the shallow `$GITHUB_WORKSPACE` checkout, which confirms the clone gets `github.sha`;
   - the working-tree contamination checks and the artifact upload.
2. The final full test run, which the doc marks as pending (`:30`).

The later tasks (fixed SSH protocol, flock recovery, re-hashing on receive, private `.env`/`storage`, permissions, `current`/`previous` switching and rollback) remain out of scope and are not reopened. No further re-review is needed unless CI fails or the code changes again.
