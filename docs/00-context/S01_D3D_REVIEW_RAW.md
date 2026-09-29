# S-01-D3d — Claude read-only reports

Session: 0a32706b-9244-40da-99d2-137fac986487. Both runs completed with readOnlyViolation=false. Reports below are reviewer claims; actual test outcomes are in S01_D3D_REVIEW.md.

## Initial

# S-01-D3d independent review (read-only), base a22ef86

**Verdict: I found no blockers. The code is acceptable once Linux CI passes.** I recommend fixing F1 and F2 before the gate is installed live. I did not edit, write, run anything or spawn agents, and I did not write a plan file because you asked for no writes.

**What I read:** `UploadInbox.php`, `GateUpgrade.php`, `upload-gate.php`, `build-upload-bootstrap.php`, `StagingUploadTest.php` and `S01_D3D_REVIEW.md`. For context I also read `BundleReceiver.php`, the current `staging-gate.php`, `BootstrapInstaller.php`, `build-bootstrap.php`, `receive-bundle.php`, the D3d row in `TASK_BOARD.md` and the runner list in `ci.yml`.

## Checked against the contract and holding

- **Command boundary** (`upload-gate.php:10-21`): only two commands get through, the exact probe and `crm-staging-upload` plus one lowercase 64-character SHA256. `\A…\z` rejects a trailing newline. The upload path is fixed, and nothing the caller sends becomes a path or runs as a command. There is no shell, SFTP, ZIP opening, activation, environment or database access. Upload also requires Linux, PHP 8.4+, a non-root user and the owner of `/home/caesar`, with `umask(0077)`.
- **Lock and recovery** (`UploadInbox.php:10-54`): the lock is a stable `upload.lock` taken with non-blocking `flock`. It is checked for symlink, hard link and owner/0600 before opening, and checked again after `chmod`. The `bundle.zip` occupied check runs before stale cleanup (`:41` then `:44`), so an existing bundle is never overwritten. A stale `bundle.part` is deleted only under the lock, and only if it is regular, owned by the account, 0600 and has one link.
  - If a receiver dies between `link()` and `unlink()`, the partial is left with 2 links. The next upload then refuses with "occupied" rather than deleting it. That is safe.
- **Gate upgrade** (`GateUpgrade.php`):
  - It shares `bootstrap.lock` with `BootstrapInstaller`, so the two cannot run at the same time.
  - The old gate must match the expected hash exactly, compared with `hash_equals`.
  - The backup is idempotent and refuses if an existing backup has different content.
  - The new gate is written as a new 0600 file, the old content is checked again, then it is swapped in with an atomic `rename`.
  - Running it again with the same gate returns `already-installed`.
  - It never references `~/.ssh`, so `authorized_keys` is untouched and the forced-command path stays the same.
- **Generator:** all three `require_once` lines are stripped, and the test asserts none remain. The installer is quoted with `<<'…'`, so the shell does not expand anything. It contains no key material, and the PHP path is fixed.
- **Test count** in the doc matches the source: 28 cases, of which 1+6+6 = 13 are Linux-only skips, leaving 15. I could not confirm the 42 assertions without running the tests.
- **Doc accuracy:** `S01_D3D_REVIEW.md` correctly says the full suite, the review and all live steps are still pending. It claims nothing as done that isn't.

## Findings, by priority

**F1 — Low–Medium, recommended before live paste** (`build-upload-bootstrap.php:17`, `:34`)
- **Scenario:** the embedded gate (BundleReceiver + UploadInbox + gate) becomes one base64 line of roughly 12–16 KB inside a heredoc pasted into the cPanel web terminal. Very long pasted lines can be cut or mangled. This fails safely: a cut string literal is a parse error, so nothing runs. But it may be impossible to install. The bootstrap that worked live had a far smaller payload.
- **Minimal fix:**
  - Use `var_export(chunk_split(base64_encode($gate), 76, "\n"), true)`. `base64_decode(..., true)` skips whitespace even in strict mode, and the test regex `[^\x27]+` already matches across newlines.
  - Add the delimiter-collision guard used in `build-bootstrap.php:46-48` for `"\nCAESAR_UPLOAD_GATE\n"`.

**F2 — Low, a test gap in the ordering guarantee** (`StagingUploadTest.php:63-74`)
- **Scenario:** on Linux, `bundle.part` is created as 0644 and never chmodded. If someone moved `removeStalePartial` ahead of the occupied check, `regularFile` would still throw on the permissions and leave the file alone. The test would pass anyway, and it also accepts any `RuntimeException`. So "an occupied inbox never triggers stale cleanup" is only proven on Windows, and Windows skips isn't the acceptance evidence.
- **Minimal fix:** `chmod(…/inbox/bundle.part, 0600)` and assert that the message contains `Verified inbox occupied`.

**F3 — Low, optional** (`StagingUploadTest.php:76-102`): the crash test uses a hand-written child process that takes the lock, not the real `UploadInbox` killed mid-transfer. It is valid evidence that the kernel releases the lock when the process dies. A stronger version would run the real `UploadInbox` with stdin held open, wait for `bundle.part` to appear, then send SIGKILL.

**F4 — Low, optional:** there is no test that the new gate's `crm-staging-probe` returns `protocol: 2` / `upload-only` with exit 0 or 78 and changes no files. There is also no test for an unset `SSH_ORIGINAL_COMMAND`, although the code handles it (`is_string`, `upload-gate.php:18`).

**F5 — Info, optional** (`GateUpgrade.php:48-59`): a crash between `writeNew` and `rename` leaves a `gate-new-*.php` file (0600, never executed) that later runs don't clean up. It is harmless; a note in the README would cover it.

**F6 — Info, optional** (`receive-bundle.php:15`): this harness calls `BundleReceiver` without taking `upload.lock`. If it were ever pointed at the fixed server inbox during a gate upload, `UploadInbox` would treat its active partial as stale and delete it. Fix: document "never target the fixed inbox", or route it through `UploadInbox`.

**F7 — Info, already present from D3b and deferred** (`BundleReceiver.php:26`): if `unlink(part)` fails after a successful `link`, the upload reports an error even though `bundle.zip` was published. It fails safely: retries get "occupied".

**F8 — Info, optional** (`build-upload-bootstrap.php:10-14`, `:39-45`): the file reader has no false/empty check, unlike `build-bootstrap.php:9-16`. With strict types a missing file already fails loudly with a `TypeError`. A failed write leaves a half-written output file behind.

## Not verified
- I ran nothing, so the test results, 42 assertions, Pint status and Linux CI results are all unconfirmed.
- I didn't check whether setup-php's defaults on ubuntu-24.04 include `posix`. `ci.yml` doesn't list it explicitly.

## Deferred live checks, for the owner terminal at action time
1. `ea-php84` must have `posix` loaded. Use the new probe's `ready` result after the upgrade, or check before.
2. `/home/caesar/.caesar-crm-deploy` must be exactly 0700, and `staging-gate.php` and `bootstrap.lock` exactly 0600. `BootstrapInstaller` only required `mode & 0022 == 0` (`BootstrapInstaller.php:118`). A looser existing mode makes the upgrade and upload refuse safely, so check with `stat` first.
3. The expected old-gate hash must come from the recorded bootstrap `Gate SHA-256` output or from a hash computed on the server. Compare the installer's `gate_sha256` output with the generator's `Gate SHA256`.
4. Pipe a real upload through `restrict,command=…`. Also confirm that after one successful upload the inbox stays occupied until a future consumer exists. That behaviour is by design.

## Action for Codex
Apply F1 and F2, or argue against them with evidence. F3–F8 are your call. Then run the full phpunit suite with `-d extension=zip`, `pint --test`, and Linux CI with no skips in `StagingUploadTest`. A targeted re-review is only needed if F1 or F2 is disputed. Installing the gate stays blocked until the owner confirms at action time.

## Targeted closure

# S-01-D3d targeted closure review (read-only)

**Verdict: accepted, on condition that Linux passes.** I found no blockers in the corrected code. Acceptance still depends on three things you haven't run yet: the full phpunit suite with `-d extension=zip`, `pint --test`, and Linux CI with no skips in `StagingUploadTest`. Installing the gate live still needs the owner's confirmation at the time of the action.

I read only the changed hunks: `build-upload-bootstrap.php` (whole file), `GateUpgrade.php:8-34`, and `StagingUploadTest.php:63-76` and `:262-286`.

## Corrections checked

| Item | Evidence | Result |
|---|---|---|
| **F1** base64 split into lines | `build-upload-bootstrap.php:21` uses `chunk_split(..., 76, "\n")` inside a single-quoted `var_export` literal. `base64_decode(..., true)` skips whitespace even in strict mode. The test regex `[^\x27]+` (`:279`) still matches across the newlines, and the test decodes in strict mode, so a whitespace problem would fail the test. | Closed |
| **F1** delimiter guard | `:38-40` checks the installer for `"\nCAESAR_UPLOAD_GATE\n"` before writing. The underscore in the delimiter isn't a base64 character, so a base64 line can never collide with it. | Closed |
| **F2** ordering test | `:67` sets `bundle.part` to 0600 and `:72` asserts `Verified inbox occupied`. On Linux, if the stale cleanup ran before the occupied check, it would delete the 0600 partial and `:74` would fail. So the ordering is now actually tested on Linux. | Closed |
| New `bootstrap.lock` created under umask 0022 | `GateUpgrade.php:15` still rejects a pre-existing unsafe lock before `fopen`. `:21` runs `chmod 0600` before the recheck at `:24`, so a newly created 0644 lock gets fixed before it is checked. On Linux, `test_gate_upgrade_preserves_authorizations…` creates no lock beforehand, so it exercises this path under PHPUnit's default umask. The window between `fopen` and `chmod` falls within the accepted same-UID trust boundary. | Correct |
| Lock file handle cleanup | The `chmod` failure now throws inside the `try` (`:20-33`), so `fclose` always runs. Calling `flock(LOCK_UN)` on a lock that was never acquired does nothing. | Correct |
| `php://stderr` in the installer | When PHP reads its script from stdin, it does not define the `STDIN`, `STDOUT` or `STDERR` constants, so the fix is right. The embedded gate still uses `STDERR`, which is correct because it runs as a file through the forced command. | Correct |
| Installer run for real | `:272-278` pipes the installer into PHP on stdin wherever the runtime is not the caesar account, including Windows and the Linux CI runner where `/home/caesar` is missing. It asserts exit 78 and the exact error message. The test never runs the installer on a real caesar host. | Correct |
| Source file missing or empty | `:11-14` handles it. | Closed |

## Remaining notes (not blockers)
1. If CI ever ran as root or on the caesar host, the installer-refusal assertions at `:272-278` would be skipped silently. The GitHub Ubuntu runner is not root, so this is only a note.
2. F3–F8 remain optional or deferred and are correctly not claimed as done. The crash test proves the kernel releases the lock when a controlled child process dies. It does not kill the real receiver mid-stream.
3. The live checks from the first review are still open:
   - `posix` is available in `ea-php84`.
   - The deploy directory is exactly 0700, and the gate and lock files exactly 0600.
   - The expected old-gate hash comes from the bootstrap output or the server.
   - The installer's reported `gate_sha256` matches the generator's.
   - A real upload goes through `restrict,command`.

## Required from Codex
Run the full phpunit suite, `pint --test` and Linux CI. The 45 assertions are Codex's report; I didn't run the tests. Record the Linux results in `S01_D3D_REVIEW.md` without calling any live step complete. No further Claude review is needed unless Linux CI fails in `StagingUploadTest` or the lock/installer code changes again.
