# Claude S-01-D3b read-only source review

Session: 327e2e0b-aa23-42e3-b59c-b3fb4782fd77. completed; readOnlyViolation=false. Source review only, no executed tests by reviewer.

# S-01-D3b review (read-only)

**Short answer:** I found no blockers in the source. The core claims hold up when read against the code. But two of them are only proven on paper, and one design choice moves recovery work onto the owner. **Final acceptance is not given:** the Linux-only cases have not run, and the tests below still need to be added.

**What this review is based on:**
- **Read the source:** `BundleReceiver.php`, `receive-bundle.php`, `BundleReceiverTest.php`, `S01_D3B_REVIEW.md`, `S01_D3_PLAN.md`, `S01_D3_PLAN_REVIEW.md` §2, and `check-bundle.php` for comparison.
- **Executed:** nothing by me. The Windows results (10 passed, 2 skipped, 32 assertions; full suite 75/4/284) and the Pint and diff checks are Codex's runs, and I have not checked them. The two Linux-only tests (`:147`, `:160`) have never run.
- **Checked and correct in the source:**
  - The size cap is exact. When `received == MAX`, it asks for 1 more byte, so exactly 64 MiB passes and 64 MiB + 1 is rejected (`:60-66`).
  - The deadline is shared across all reads and is not reset when bytes arrive. NaN or infinite deadlines are rejected (`:41`).
  - The `xb` open refuses a leftover or symlinked `bundle.part`.
  - The hash is compared and `fsync` runs before `link()`. `link()` does not overwrite, so a racing `bundle.zip` makes the upload fail rather than get replaced (`:111-116`).
  - An upload that stalls with matching bytes but no EOF is never published.
- **Pipe/deadline behaviour on Linux PHP 8.4 (my reasoning from PHP's stream internals, not executed):**
  - CLI `STDIN` is opened through the `php://` wrapper, so each `fread` does at most one `read(2)` once `stream_select` says data is ready.
  - `stream_select` counts bytes PHP has already buffered as ready.
  - So after a ready signal, a read should not block. That makes the documented guarantee ("limits waiting for input, not disk I/O") accurate as written, but it has not been shown on a real pipe (see I-1).

## Important findings (should be fixed or recorded before acceptance)

**I-1: The real input channel is untested for stalls and multi-chunk reads.**
- **Evidence:** the stall tests (`BundleReceiverTest.php:117-145`) use socket pairs. The only pipe test (`:147-158`) sends 7 bytes and then closes the pipe. OpenSSH on Linux passes stdin to forced commands as a pipe, so "pipe-read behaviour" is claimed but not proven.
- **Impact:** if a pipe behaves differently (a short read, or buffering interacting with `stream_select`), nothing catches it.
- **Smallest fix:** add one Linux-only test in the same process. Start a PHP child with `proc_open` that writes more than 64 KiB in several pieces and then sleeps. Pass its stdout pipe to `receive()` with a deadline of about 0.3 s. Expect "deadline exceeded", no `.part` and no `.zip`. Add a second case where the child exits, and expect the bundle to be published.

**I-2: "A concurrently created bundle cannot be replaced" and the dangling-symlink rejection are claimed but never tested.**
- **Evidence:** `S01_D3B_REVIEW.md:20` makes the claim. No test creates `bundle.zip` after validation has passed, and none creates a dangling symlink at `bundle.zip`.
- **Impact:** the main publication guarantee rests only on reading the code.
- **Smallest fix (Linux):**
  1. Run `receive-bundle.php` through Symfony `Process` with an `InputStream`, and write the payload.
  2. Poll until `bundle.part` exists. That proves validation has already passed.
  3. Write `bundle.zip` with other content, then close the input.
  4. Expect exit 78, `bundle.zip` still holding the other content, and no `.part`.
  5. Separately, create `symlink('missing', inbox/bundle.zip)` and expect "already contains a bundle".

**I-3: A leftover partial file blocks every later deploy, and only the owner can clear it.**
- **Evidence:** the `xb` open on `bundle.part` (`:17-19`) acts as the lock. Any kill, crash or OOM leaves a `.part` behind, and every later deploy is refused until the owner inspects it (`S01_D3B_REVIEW.md:21`). The plan review (§2, "under a non-blocking flock") specified a `flock` instead.
  - When the kernel releases the lock after the holder dies, the next run knows the leftover part is stale, so deleting it is not blind.
- **Impact:** the owner asked for automated uploads. This design turns every killed upload into a cPanel Terminal task. It is not a security flaw.
- **Smallest fix:** choose one:
  - (a) Now: open `inbox/.lock` with `c` and take `flock(LOCK_EX|LOCK_NB)`. While holding the lock, delete any existing `.part` as provably stale.
  - (b) Record it explicitly as a required input to the fixed-SSH-command slice, and note the manual recovery procedure until then.

  (b) is acceptable for this slice. It must not be left implicit.

**I-4: The 120 s total deadline against the 64 MiB cap is an unverified operating assumption.**
- **Evidence:** a full-size bundle needs a sustained upload of about 0.56 MB/s (`:8-10`). Neither the real bundle size (vendor/ included) nor the owner's upload speed has been measured.
- **Impact:** real deploys could fail every time on a slow link.
- **Smallest fix:** no code change now. Record it as an assumption, and measure the real bundle size in the builder slice before the SSH command fixes these constants. Don't raise the limit on a guess.

**I-5: A `bundle.zip` being present does not mean it matches the SHA of the current request.**
- **Evidence:** after a successful `link()`, a failed cleanup leaves a valid zip, and the CLI still exits 78 (`:29-31`). An unconsumed zip can also stay behind from an earlier SHA.
- **Impact:** if the future consumer trusts the file just because it exists, a later request could run a bundle that doesn't match its SHA.
- **Smallest fix:** add a sentence to the handoff: the consumer slice must re-hash `bundle.zip` against the SHA in the request before libzip opens it. D3 plan line 13 already requires hash-before-open, so this just ties the two together.

## Optional
- **O-1:** `unlink` (`:29`), `fileperms`/`fileowner` (`:47`) and `fclose` are not silenced with `@`. The CLI's `display_errors` goes to STDOUT, so a warning can print server paths into output that the future protocol will parse. Use `@` consistently, or set `ini_set('display_errors','stderr')` in the CLI script.
- **O-2:** if cleanup in `finally` throws, its message replaces the original failure, such as a hash mismatch (`:27-31`). PHP chains the original as `getPrevious()`, but the CLI only prints the last message. Printing the previous one too would help diagnosis.
- **O-3:** the test name `test_verified_bytes_are_published_once_without_execution` (`:30`) claims something it doesn't check. Nothing would execute the payload anyway, so rename it.
- **O-4:** the plan review's free-space pre-check and declared byte count were not implemented. Relying on EOF plus the hash is sound, and ENOSPC fails closed through `fwrite`/`fsync`. Just record the deviation in the D3b reference.
- **O-5:** if the Linux CI `TMPDIR` path contains a symlink, the canonical check at `:44` fails every test. That fails closed, but it will look like a CI failure, not a code failure.

## Not verified
- Any Linux execution, PHP 8.4 pipe behaviour, `link()` on the target filesystem (including cPanel/CageFS `protected_hardlinks`), and the 0600/0700 modes on Linux.
- Behaviour under a real `sshd` forced command, signal handling on SSH disconnect, and a real ENOSPC or quota failure.

## Next steps
- **For Codex:** add the I-1 and I-2 tests, decide I-3 as (a) or (b), and record I-4 and I-5 in `S01_D3B_REVIEW.md`/the handoff. Then run Linux CI. I only need a targeted re-review of I-1 through I-3.
- **For the owner:** nothing yet. I-3(b) and I-4 only affect later slices.

I didn't write a plan file: I have no write tool here and you asked for read-only.
