# S-01-D3e — received bundle preflight (code verified)

Owner: Codex. Targeted independent code re-review and Linux CI passed; do not install or activate.

This slice copies a received inbox bundle into a new private file while hashing and enforcing a 64 MiB limit, then uses the existing ReleaseBundle validator/extractor to create a new private candidate. It never runs Artisan, changes the public document root, connects to a database, or activates a candidate. The expected SHA256 must still come from a reviewed, approved release manifest; a client-supplied digest alone is not provenance. The shared hosting UID is not an isolation boundary.

The current API requires existing canonical private inbox/candidate-root directories. A failed extraction may leave a private incomplete candidate for inspection; no consumer may treat a directory alone as a complete release. A completion marker, runtime setup, public switch and rollback belong to later slices.

Local Windows checks cover matching digest, mismatched digest, hard-linked source, invalid ZIP and an entry CRC failure after extraction starts. Linux CI executed the mode tests. Linux owner checks have no non-owner fixture in unprivileged CI; live ownership remains an explicit verification requirement.

Claude's first read-only review found test gaps and that a failed extraction could look like a successful candidate. The extractor now uses an `incomplete-` directory and renames it to `candidate-` only after extraction succeeds. Targeted read-only re-review accepted the changes. The first Linux CI run exposed an invalid-ZIP test fixture with too-broad default file permissions; the test now explicitly sets mode `0600`, without changing the production guard. Commit `4e61fb3` passed the push run `36629046816` and PR run `36629052490`, including PHP 8.4 and secret scanning. The received inbox bundle is deliberately retained; UploadInbox will refuse a second upload until a separate, reviewed consume/cleanup step owns that transition. Do not clear the inbox manually to make a retry pass. There is no live transport or server execution evidence for this slice.
