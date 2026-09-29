# S-01-D3b — bounded transport inbox

Status: implemented locally; independent review and Linux CI pending. No server change.
Owner: Codex; reviewer: Claude (read-only).
Base: `274a8229bd58966316c9ac1080138cc01abfece5`.
Scope: BundleReceiver.php, receive-bundle.php, BundleReceiverTest.php only, plus this reference and delivery/state records.

## Authority and constraints

See [D3 contract](S01_D3_PLAN.md), [D3 plan review](S01_D3_PLAN_REVIEW.md), D-223 in [decisions](DECISIONS.md), and [S-01 acceptance](../01-planning/S01_ACCEPTANCE_CRITERIA.md).
Shared UID risk remains accepted, not solved. No old-app/Production access, database changes, private-key upload, gate replacement or Laravel activation.
Owner supplied `caesar_crm_stg` as the dedicated user for `caesar_crm_staging`; no password received and no connectivity verified.

## Implemented contract

- Raw stream ends at EOF, maximum 64 MiB; empty input rejected. Caller supplies lowercase SHA256. Matching hash proves transport integrity, **not** reviewed-source provenance or safe ZIP contents.
- Monotonic input deadline, at most 120 seconds, shared across all chunks (not reset for progress). stream_select bounds waiting for incoming bytes/EOF; deadline checked between reads. Filesystem syscalls are synchronous, not cancellable, so this is not a hard process deadline during stalled disk I/O.
- Existing canonical inbox required. On Linux it must be current-UID-owned and mode0700. Exclusive `bundle.part` prevents concurrent receivers and refuses stale partials without removing them.
- New part mode0600; hash checked before publication. File fflush/fsync then hardlink to `bundle.zip` creates a non-replacing name. Part removed in finally. No directory durability proof or activation/completeness marker is claimed.
- A pre-existing bundle (including dangling symlink) is rejected; a concurrently created bundle cannot be replaced by link. Same-UID malicious mutation remains outside the boundary, as disclosed in D-223.
- Normal failures remove only the part this invocation created. Kill/crash can leave a part; owner must inspect it, never force retry by blindly deleting inbox contents. A cleanup failure is explicit; after publication a valid zip may remain even if cleanup fails.
- Linux CLI harness `receive-bundle.php CANONICAL_PRIVATE_INBOX SHA256` reads stdin. Exit64 usage/platform refusal, exit78 runtime rejection. It is **not installed**, and its path arguments are for a trusted local harness, not an allowed SSH protocol. Live gate remains probe-only.
- No archive opening, extraction, code execution, secret reading, DB connection, shell dispatch or public-root write.

## Verification and remaining work

Real filesystem + socket streams + Linux subprocess stdin; exact64MiB and one-byte-over variants; empty/truncated/corrupt payloads; stalled input and matching bytes without EOF; existing bundle/partial preservation; Unix modes/symlinks; multi-chunk Linux pipes with EOF/stall and concurrent publication race.
Local Windows final run: 16 cases, 10 passed /6 Linux-only skips /32 assertions. Full suite83 cases,75 passed /8 platform skips /284 assertions. Pint and git diff --check passed. Linux results pending.
Independent review and Linux execution required before acceptance. Builder/provenance, fixed SSH request, expected-hash gate installer upgrade, private env setup, atomic activation and live rollback remain separate slices. S-01 is not complete.

## First independent review and disposition

Claude session327e2e0b-aa23-42e3-b59c-b3fb4782fd77 completed read-only with readOnlyViolation=false. [Raw report](S01_D3B_REVIEW_RAW.md). No source blocker; acceptance pending targeted tests and Linux evidence.
- I-1: added actual Linux child stdout pipe with150000 bytes in five writes; EOF success versus stalled-writer timeout.
- I-2: added real CLI/InputStream race after part creation, ensuring a competing zip is preserved and exit78; added dangling zip symlink refusal.
- I-3: option(b) for this transport-only slice. Stale part recovery remains an explicit requirement **before fixed SSH upload activation**, not a permanent owner chore. Installer/gate slice must choose reviewed locked recovery using protected flock and validate stale regular-file ownership/link count before removal. Existing x-open is not kernel-lock recovery; do not enable uploads as if this were solved.
- I-4: 120seconds/64MiB is an operating assumption, not measured bandwidth. Builder must measure real artifact size and first transport must measure transfer time before fixing live limits; do not increase speculatively.
- I-5: future consumer must re-hash the zip against the current request's expected SHA256 before libzip opens it. Existence, prior success, cleanup failure, or old request hash never authorize extraction or activation.
- O-1: CLI warnings go to stderr, not success stdout. O-2: cleanup failure prioritizes required inbox inspection, and no success is reported; generic previous error need not become a wire protocol. O-3: renamed test to actual publication/preservation behavior. O-4: no declared byte count or free-space precheck: bounded EOF+SHA is deliberate, writes/fsync fail closed; quota/ENOSPC fault injection still unverified. O-5: temp-directory realpath portability belongs to test fixtures, not weakened production validation.
- API reasoning checked against [PHP stream_select](https://www.php.net/manual/en/function.stream-select.php); Linux pipe tests remain mandatory rather than treating docs/source reasoning as executed evidence.

## Targeted rereview

Same Claude session completed read-only (readOnlyViolation=false); accepted I-2 and I-3/I-4/I-5 dispositions. R-1 accepted/fixed exactly as requested: wait up to5seconds for child pipe readiness before starting0.3second receive deadline, excluding PHP startup. Child display_errors goes to stderr. Reviewer explicitly said no further rereview needed for this exact change; Linux evidence remains required. D-1 counts corrected; D-2 carried into handoff/task board. Full raw rereview kept in external relay artifacts `caesar-s01-d3b-rereview-20260929`.

## First Linux evidence and warning correction

Sourcee9f7074: push36545053185/PR36545058457 succeeded; actual pipe EOF/stall, destination race, dangling symlink and Unix modes all ran, no skips. Full78passed/5warnings/315assertions:4 prior Foundation warnings plus one new fopen File-exists warning from expected busy-part test. Do not call that a warning-free transport run. Corrected fopen only with narrowly scoped E_WARNING-to-RuntimeException translation and finally restore_error_handler, replacing @fopen; exclusive xb and failure message unchanged, no other upload deleted. Microreview/final Linux rerun pending.

Claude microreview completed same session, readOnlyViolation=false; accepted createPartial ownership, narrow handler restoration, unchanged fail-closed semantics and no weakened test. Final Linux rerun must show the busy-part test passing without the native fopen warning, all Linux cases executed, and only the4 pre-existing Foundation warnings. NUL/path/protocol validation and target-hardlink checks remain future fixed-gate/installer obligations, not live claims.
