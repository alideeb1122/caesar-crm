# Staging SSH gate — S-01-D1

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
