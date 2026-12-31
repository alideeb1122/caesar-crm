# Staging SSH gate — S-01-D1

Existing published releases accept only 0711, or 0750 with the actual `nobody`
group. Owner/canonical-directory/no-symlink/no-group-or-world-write checks remain
mandatory; receipts and private-file identities are unchanged. Upgrade does not
chmod or chown an existing release. New release layout remains 0711. The Linux
regression fixture needs a real `nobody` group and passwordless `sudo chgrp` on
one owned temporary directory; CI provisions the group on its disposable runner.

## Mandatory cPanel step for future Caesar staging uploads

Include this in each generated staging activation wrapper after the new current
target and live schema checks succeed, before printing ACTIVATION_OK. Also
refresh after a verified rollback switch. Never run on prepare, check or cleanup.

~~~bash
test "$(id -un)" = caesar || exit 70
test ! -L /home/caesar/.lsphp_restart.txt || exit 71
touch /home/caesar/.lsphp_restart.txt || { echo PHP_REFRESH_PENDING; exit 72; }
echo PHP_REFRESH_REQUESTED
~~~

This requests an account-wide LiteSpeed detached PHP refresh. An error here is
post-switch: inspect current and retry only the refresh, never migrations.
A successful touch does not verify the web response. Open a fresh authenticated
page and verify a release-specific change before cleanup. For tickets, select
cash, Erbil, transfer and check the channels without saving. A matching static
asset or a successful view:clear alone cannot prove the running PHP version.

## Reviewed candidate: existing-release upgrade (LIVE1-UPGRADE)

`build-trusted-bootstrap.php upgrade MANIFEST EXPECTED_COMMIT NEW_OUTPUT`
generates a trusted cPanel paste using the same reviewed archive/inventory/
runtime checks as first install. It requires an existing relative current link,
valid owned published receipts and unchanged PHP8.4 handler, refuses the same
source or incomplete/next-link residue, and atomically renames a sibling link
over current. The prior release stays intact and is named in previous_release.
The existing private shared.env is required and never replaced; upgrade accepts
log/smtp and identity-off/on while retaining all staging HTTPS/session invariants.
No migrations, mail delivery, account creation or SSH capability change occurs.
Before switching, both source artifact and generated tool need review/CI. A failed
publication may leave private candidate/incomplete or unpublished files: inspect,
do not delete or rerun first install or upgrade. Code-only rollback needs its own pinned
operator command and live checks; it does not undo database changes. Candidate
implementation/testing is not evidence of a live switch.

## Current candidate: trusted first install (ACT1)

The deployed SSH key stays protocol2, upload-only. ACT1 is a reviewed-code
candidate, not installed or an enabled deployment command. The older sections
below describe prior increments; see S01_D4_ACT1_REVIEW.md for current evidence.

After immutable review/CI, build-trusted-bootstrap.php generates public-source
cPanel Terminal pastes: `park-old NEW_OUTPUT` preserves only the known old inbox
bundle; `install MANIFEST EXPECTED_COMMIT NEW_OUTPUT` installs only that approved
manifest's release. Output must be new. No downloads/eval, manual file uploads,
SSH key upgrade, database/migrations, SMTP, live accounts or readiness unlocking.
The forced SSH environment/root/wrong-account/missing zip runtime is refused.

The first-install tool leaves old public unchanged and candidate/archive pairs
private, uses a separate activation lock (not a nested upload lock), and checks
archive/candidate/copy bytes before adding exactly the runtime links/handler.
If no shared.env exists it creates identity-off staging/file-session/cache/log
mail configuration and a fresh server-only APP_KEY at0600; an existing env is
validated, never replaced. Keys/credentials are never printed or embedded.

New releases have traverse-only0711 ancestors, public0755/0644 and private
0700/0600. ACME uses a separate readable tree, not private shared/.well-known.
The captured cPanel PHP8.4 handler is preserved inside each new public.htaccess.
Existing roots/modes are not loosened. First install refuses existing current,
nonempty releases or residue. Failure may retain private config/candidate or
incomplete files for inspection; do not delete them blindly to force a retry.

Reviewed recovery boundary: if no `current` exists (including dangling links),
the domain still uses the unchanged old public directory, and inspection proves
one exact `.incomplete-<candidate-id>` or unpublished `<commit-prefix>-<id>`
belongs to this attempted install, an operator may quarantine that one directory
outside `releases/` in a new private deploy recovery directory. The recovery
command must be separately checked against the actual canonical path, ownership,
links and receipt; no recursive/glob cleanup is supplied. Preserve the received
archive/candidate pair, shared configuration/key and ACME tree. With releases
empty again, rerun the same verified install command. Unknown state, an existing
current or a switched domain requires inspection, not this first-install retry.

The old ACME tree and release Composer/layout identity are checked read-only
before consuming the inbox or extracting a release. A missing original
`.well-known` means no files to preserve; a new empty challenge directory is
created. Existing unsafe trees refuse without consuming the inbox.
New ACME copies are built in the fixed sibling `.acme-incomplete` and published
by rename only after copying finishes. Any such incomplete sibling is refused
before consumption and needs separately reviewed repair from the preserved
source, not automatic retry or deletion. Existing safe ACME trees are retained
and require a 0755 challenge directory; that directory is not a completion
marker. Cached-candidate comparison precedes extraction.

The operator changes only staging's document root after runtime checks. First
rollback restores the original document-root setting, not files or schema.
Actual PHP UID/HTTPS/LiteSpeed/AutoSSL renewal are live gates, not proven by CLI
or a currently valid certificate. Multi-release/cache behaviour is out of scope.
At ACT1, `/` must render the real Laravel welcome page; `/up` is expected to
return503 until the separate dedicated-database configuration/validation card.
That response is not an identity/login readiness claim. Before generating an
install paste, the operator verifies the GitHub artifact API digest, workflow
source commit, manifest source commit and bundle bytes/SHA; the generator does
not independently attest GitHub origin for an arbitrary local manifest.

This first increment is **probe-only**, not an uploader or deployment service.
The standalone CLI file runs outside Laravel so a broken application cannot
prevent the connection check. It never runs the supplied SSH command, boots
the application, accesses credentials, changes files, or connects to a database.

Accepted request: exactly `crm-staging-probe` (no arguments or whitespace).
Exit codes: `0` runtime ready; `64` request denied; `78` PHP/extension prerequisite
missing. JSON readiness does not prove database access, HTTP health, deployment,
or rollback.
Readiness covers only the CLI interpreter and configuration used by the forced
command, not cPanel's web PHP handler. Pin `/usr/local/bin/ea-php84` explicitly
in the forced command; HTTP runtime verification remains a separate gate.

## Bootstrap — implemented locally, not installed yet (S-01-D2)

The reviewed bootstrap must install the gate outside the document root and
authorize the dedicated public key with a forced command and OpenSSH `restrict`.
Keep the private key local. Do not use cPanel's unrestricted Authorize action.
Preserve unrelated keys and reject unexpected existing/symlinked targets.
Pin the independently verified server host key and require strict host checking.

`build-bootstrap.php PUBLIC_KEY_PATH NEW_OUTPUT_PATH` creates one shell heredoc
to paste into the authenticated cPanel Terminal. It embeds the installer and
reviewed gate, with the **public** key only. It performs no downloads or eval.
No Composer/application deployment or private-key upload occurs in this step.

The command explicitly uses `/usr/local/bin/ea-php84`, checks PHP 8.4+, Linux,
non-root UID and ownership of canonical `/home/caesar`, and installs only:

- `/home/caesar/.caesar-crm-deploy/staging-gate.php` (0600, directory 0700).
- A `restrict,command="/usr/local/bin/ea-php84 /home/caesar/.caesar-crm-deploy/staging-gate.php"`
  entry for the supplied key in `/home/caesar/.ssh/authorized_keys` (0600).
- A bootstrap lock and a protected copy of prior authorized_keys, if it existed.

Existing unrelated lines are retained byte-for-byte; an exact restricted entry
is repeatable. Different gate contents, unexpected authorization for the same
key, symlinks, hard links, wrong owners, and group/world-writable targets fail
closed. Key-file replacement is atomic after a content recheck; the installer
lock coordinates its own invocations, not cPanel or hostile same-UID processes.
New gate/lock/directories and backups may remain after a failed authorization;
failure never enables unrestricted access. Do not force retry by deleting files.

After pasting, share the JSON result (or failure message). Only then test SSH
with the dedicated private key, pinned known_hosts, StrictHostKeyChecking=yes,
IdentitiesOnly=yes and BatchMode=yes. Require the allowed probe to work and
arbitrary commands, shell and subsystems to fail. `restrict` enforcement and
HTTP PHP are live checks, not proven by local tests.

Recovery: use the already authenticated cPanel Terminal, not this restricted
key. Preserve any newer unrelated entries; remove only the exact added entry
after inspection. A backup is evidence, not permission to blindly restore the
whole key file. Do not use cPanel Authorize for this key afterward: it could
add an unrestricted duplicate. Leave its imported `.pub` file as it is.

Application uploads will be automated in the next deployment increment.
This gate deliberately denies scp, sftp, rsync and deployments until a bounded
deployment protocol is implemented and reviewed.

Forced commands restrict this key's entry points; they do not create OS-level
isolation between applications sharing the `caesar` hosting account.
