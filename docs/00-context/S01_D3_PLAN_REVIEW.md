# S-01-D3 — Claude planning review

Session: 2cf70d23-000d-4cc0-a25e-d8099192d56a. Read-only, completed 2026-09-29. Raw report below; proposals are not owner decisions or implemented results.

## Codex disposition

- Accept the shared-UID finding: deploying PHP/Artisan under caesar can access other account files. Force command is accident/entry-point containment, not containment of application code or a compromised deployment key. Do not activate deploy without explicit owner direction about this concrete risk.
- Prefer first automation from the local machine using the existing local key; no GitHub private-key/environment-secret write authorized yet. This still uploads app files automatically, not by the owner using File Manager. CI-triggered deployment remains S-01 acceptance work after separate secret placement and branch/environment controls.
- Stable public shim preserving cPanel and ACME is a plausible proposed layout, not yet verified with HTTP/runtime permissions. Never assume it is already approved/working.
- Correct reviewer inference: rrsync not in PATH is not proof it is uninstalled. No parser should be selected solely on that premise.
- Do not automatically adopt a bespoke ustar parser. Compare a bounded ZIP stream reader using verified ZipArchive capabilities versus available restricted existing tooling before code; avoid two parsers disagreeing and reject unsafe types/paths/duplicates and quota/time limits. Target ZipArchive availability has not been established by probe.
- No installer v2, upload, new server gate, DB connection, schema migration, GitHub deployment secret, or application activation occurred in this review.
- Owner's full dedicated DB username remains requested; password must not be posted in chat or committed.

## Raw reviewer report

I've reviewed S-01-D3 as a read-only reviewer. I didn't create a plan file and didn't change anything, because this session only gave me read tools (no Write or ExitPlanMode). The review is below.

# S-01-D3 review: staging deployment design

**Phase:** Planning review of `docs/00-context/S01_D3_PLAN.md`. Base is `a107a22`.
**What I read:** `S01_D3_PLAN.md`, `S01_ACCEPTANCE_CRITERIA.md`, D-030, the S-01-D rows in `TASK_BOARD.md`, `tools/deploy/staging-gate.php`, `BootstrapInstaller.php`, `tools/deploy/README.md`, `.github/workflows/ci.yml`, `public/index.php`, `public/.htaccess`, `bootstrap/app.php`. I also checked whether there are frontend assets: there are no `package.json`, `vite.config` or `@vite`/`asset()` calls.

## 0. Evidence: live versus proposed

| Item | Status |
|---|---|
| Restricted key, forced command, probe works, shell/SFTP/other commands denied, PHP 8.4.25 | Live, according to the contract text (I didn't see the raw output) |
| Pinned host key, `ea-php84`, rsync/tar/git present, rrsync missing from PATH | Live, according to the contract |
| Staging docroot holds cPanel's `.htaccess`, `.well-known`, `cgi-bin` | Live, according to the contract (I didn't see the file contents) |
| DB user, its grants, and whether it can connect | **Not verified** |
| Web PHP handler (FPM, lsapi or CGI), which user it runs as, file permissions | **Not verified.** The probe only covers the CLI |
| Everything below | **Proposal** |

## 1. Most important finding (blocker, owner decision)

**F1 (Critical):** Once deploy works, the key can run arbitrary code as the `caesar` user. The deployed PHP runs as `caesar`, both over the web and through `artisan`. That code can read the old apps' files and database credentials, and it can rewrite `~/.ssh/authorized_keys`.

- So the forced command and the careful archive checks stop accidents and corrupted bundles. They do **not** stop anyone who holds the key or controls CI.
- The real security boundaries are:
  - who holds the key,
  - that CI builds only from a reviewed `main` commit,
  - GitHub environment protection.
- The only real isolation is a separate cPanel account (or hosting user) for staging.
- **Decision needed from the owner:** either ask the host for a separate account, or accept this risk explicitly in writing as a D-xxx entry.
- This also means the extractor shouldn't be over-engineered. It needs to be correct and fail closed. It doesn't need to withstand an adversary.

## 2. Chosen design: Candidate A with a stable shim, one parser, no rrsync

**Why not Candidate B (rrsync):**
- rrsync isn't installed. Modern rrsync is a Python script, so it would add a dependency.
- It needs a second entry point (a sync step and then a deploy step) plus rsync server-argument checks.
- It still needs the same staging, verification and switch logic.
- Its delta transfer saves little at this size, and `ssh -C` gives compression on the wire anyway.

It adds complexity without adding safety.

**Server layout** (siblings under `/home/caesar/caesar-crm-staging/`, all outside the docroot):
```
public/            ← real cPanel docroot; never renamed or replaced
  .htaccess        ← cPanel handler lines kept byte-for-byte + our marked block
  .well-known/ cgi-bin/   ← untouched
  index.php        ← stable shim (installed once, not per deploy)
current            ← symlink → releases/<commit>
releases/<commit>/ ← immutable; bootstrap/cache per release
shared/.env (0600), shared/storage/
inbox/             ← private .part uploads
```

**Shim, about 6 lines:**
- It calls `readlink(__DIR__.'/../current')` and checks the basename with the regex `^[0-9a-f]{40}$`. If the check fails, it returns 503.
- Then it does `require __DIR__.'/../releases/'.$id.'/public/index.php'`.
- Using `readlink` together with an explicit `releases/<id>` path avoids PHP's realpath cache. Otherwise the web server could keep serving the old release for up to about 120 seconds after a switch.
- Each request loads a complete release. Laravel's `__DIR__`, `public_path`, `bootstrap/cache` and maintenance path all resolve inside that release.
- There are no frontend assets today. If Vite arrives later, copy the hashed files into `public/build` additively before the switch. **Don't build that now.**

**cPanel and ACME are preserved because:**
- the docroot is never renamed or replaced with a symlink;
- `.well-known` is served directly (Laravel's `!-f` rule);
- nothing under `public/` changes after install;
- our rewrite block sits between `# BEGIN caesar-crm` and `# END caesar-crm` markers, outside cPanel's handler block.

**Gate v2** (same file path, so `authorized_keys` never has to change). It dispatches on an exact match of `SSH_ORIGINAL_COMMAND` and never goes through a shell:
- `crm-staging-probe`: unchanged.
- `crm-staging-deploy <40hex> <64hex sha256> <bytes>`: parsed with a strict regex over the whole string. The tar comes in on stdin.
- `crm-staging-rollback`: takes no arguments. It switches to the recorded previous release.
- `crm-staging-status`: returns JSON with the current and previous commit, and nothing else.

**Deploy steps** (under a non-blocking `flock`; any failure leaves `current` unchanged):
1. Check the byte limit (e.g. 64 MiB) and free space. Read exactly N bytes into `inbox/*.part`, hashing as it reads, with an overall deadline so stalled input fails. A short read, a failed write (quota) or a hash mismatch deletes the part file and exits.
2. **One ustar reader in PHP** that both validates and extracts, into a fresh `releases/.tmp-<rand>` created with mode 0700. It accepts only type `0`/`\0` (regular file) and `5` (directory). It rejects:
   - pax, GNU longname (`x`/`g`/`L`/`K`), symlinks, hardlinks and device entries;
   - absolute paths, `.`, `..`, empty or backslash components;
   - duplicate paths, bad checksums, truncation, trailing data, and too many entries.

   The bundle is uncompressed, so there's no compression bomb: the size is exactly the byte count. I'm choosing this over GNU tar because pre-validating with one parser and extracting with another invites the two to disagree. It also avoids depending on the server's tar version and parsing `tar -tv` output. `PharData` is rejected: it isn't in the required extensions and its symlink handling is unclear.
3. The gate creates the `storage` and `.env` links itself, with fixed targets. The bundle itself never contains links. It also checks that `shared/.env` is 0600 and owned by the right user.
4. Run `ea-php84 artisan config:cache`, `route:cache` and `view:cache` using `proc_open` with an argv array and a timeout. This also triggers Composer's `platform_check`, so a wrong PHP version or missing extension fails here. View-cache file names include the release path, so the new and old releases don't collide in the shared storage.
5. Write the marker file (commit and artifact hash), then `rename` the temp directory to `releases/<commit>`. If that commit already exists with a valid marker, skip extraction (reruns are idempotent).
6. Switch: `symlink(current.new)` then `rename()` over `current`, which is atomic. Record the previous release.
7. Delete old releases, keeping 3 (current, previous and one more). The deletion must not follow symlinks, because each release has a `storage` link.

**Building the bundle in CI (a job after `secrets` and `php` on `main` only):**
- Start from `git archive <sha>`. That includes only tracked files, so no `.env`, logs or local state.
- Mark `docs/`, `tests/`, `tools/` and `.github/` as `export-ignore` in `.gitattributes`.
- Run `composer install --no-dev --classmap-authoritative`.
- Build with `tar --format=ustar --sort=name --owner=0 --group=0 --numeric-owner --mtime=@<commit time>`. If a path is too long for ustar, the build fails in CI rather than on the server.

**Private secrets:**
- The owner creates `shared/.env` in the cPanel Terminal (`umask 077`), including an `APP_KEY` generated there.
- Codex and CI never see the DB password.
- The first deploy's preflight checks the DB connection. It outputs only a boolean: can it connect, and do the grants cover only `caesar_crm_staging`.

## 3. Updating the gate without unrestricted access

- Installer v2 is pasted by the owner into the already-authenticated cPanel Terminal, the same trusted channel used for D2.
- It replaces the gate only if the current hash equals the pinned D2 gate hash. It writes to a temp file and renames it.
- It creates the layout, the shim and the `.htaccess` block. It keeps a backup and refuses to continue if it finds unexpected `RewriteEngine` lines outside cPanel's block.
- The forced command path doesn't change, so **`authorized_keys` is never touched**.
- The key must never update its own gate. That capability would amount to unrestricted access.

## 4. Blockers needing owner or hosting input

- **B1:** The F1 decision: a separate account, or written acceptance of the risk.
- **B2:** The DB user name and its grants. Do we need a separate migrations user (the acceptance criteria say to separate them "where cPanel allows")? For S-01 I'd use only a runtime user, with the file driver for sessions and cache and no migrations.
- **B3:** Where CI deploys from. It needs the private key and `known_hosts` stored as GitHub **Environment** secrets, limited to `main`. Can the host's firewall (CSF/cPHulk) accept SSH from GitHub runner IPs, which change? If not, the fallback is deploying manually from the owner's machine.
- **B4:** The staging domain, whether AutoSSL is active, and confirmation that no other vhost's docroot contains `/home/caesar/caesar-crm-staging`.
- **B5:** Non-secret facts from the owner's terminal: the `.htaccess` handler lines, the web PHP handler type and user, and the disk quota.

## 5. Checks Codex can run safely now

- Local and Linux CI tests only. Live, only `crm-staging-probe`.
- Tests should use the real filesystem and real processes, with data-driven cases for:
  - each rejected tar type;
  - traversal, absolute paths and duplicates;
  - truncated input, over-limit size and hash mismatch;
  - stalled stdin (a pipe held open);
  - a failing `config:cache` leaving `current` unchanged;
  - reruns of the same commit;
  - rollback;
  - deletion not following the `storage` link;
  - a fixture of cPanel's `public/` preserved byte-for-byte;
  - installer v2 refusing an unexpected gate hash or `.htaccess`.

## 6. Rollout increments

1. **R0:** Owner decides B1 and B3, and records it in `DECISIONS.md`.
2. **R1:** Codex builds gate v2, the ustar reader, installer v2, the bundle build script and the tests, and gets Linux CI passing.
3. **R2:** Targeted Claude review.
4. **R3:** Owner pastes installer v2. Live SSH checks: probe works, unknown commands are denied, shell and SFTP are denied.
5. **R4:** Owner creates `shared/.env`. Codex deploys a reviewed commit **manually** from the local machine. Then check:
   - `/up` returns 200 and `status` shows the right commit;
   - `/.env`, `/storage/logs/laravel.log`, `/composer.json` and `/current/.env` all return 404.
6. **R5:** Live negative tests:
   - a corrupted artifact leaves the previous release running;
   - a commit whose `config:cache` fails leaves it running too;
   - rollback returns the previous commit;
   - rerunning the same commit changes nothing.
7. **R6:** Turn on the CI deploy job for `main` only, with `concurrency: staging-deploy` and `cancel-in-progress: false`.
8. **R7:** Update `VERIFICATION.md`, `CHANGELOG.md` and `PROJECT_STATE.md`. Don't claim S-01 is done before this.

## 7. Not verified / remaining risks

- `/up` can't show the commit, because the acceptance criteria forbid exposing the version. So "the new release is live" is proven with `status` over SSH plus `/up` returning 200.
- If the web PHP doesn't run as `caesar`, the release file permissions need changing (B5).
- `disk_free_space` may not reflect the cPanel quota, so failed writes must be handled as fail-closed. This is covered by tests.
- Automatic rollback after a failed HTTP check is left to the client (CI calls `crm-staging-rollback`). If CI dies in between, staging stays broken until someone intervenes, which is acceptable for staging.
- I haven't seen `routes/health.php` or the raw D2 live output.

**Next step for Codex:** Reply to F1 and the chosen design with evidence. After the owner decides B1 and B3, start R1.
