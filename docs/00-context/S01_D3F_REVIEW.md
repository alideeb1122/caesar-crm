# S-01-D3f — local verified inbox consumption

Status: local code and tests prepared for Linux CI; no D3f server installation, activation, database change or public-file change. The earlier upload-only gate has received a verified bundle.

## Scope and contract

- `ConsumedInbox::consume()` is a local-only library API. It does not modify the installed upload-only gate or add a remote command. A future, separately reviewed entry point must hard-code the existing private staging paths and call this API only after approval and Linux CI.
- Its SHA256 argument must come from the exact reviewed release-bundle build/manifest associated with the approved Git commit, independently of the upload request. Never derive an "approved" SHA from the inbox file, the client's upload claim, or the gate response. Tests hash their own fixture only to arrange scenarios. No human needs to upload application files by hand.
- Under the same `upload.lock` as the receiver, it verifies the pre-existing protected inbox bundle, creates a private extracted candidate through D3e, rechecks source identity and SHA256, and moves that same bundle to `received-<id>.zip` beside `candidate-<id>`. Both directories must be on the same filesystem. The inbox is freed only after the candidate is verified and the archive move succeeds.
- A pair of `candidate-<id>` and `received-<id>.zip` is the minimum completion marker for this step, not proof of a deployable release. A later activation step must independently check both, re-hash the archive against the reviewed manifest, check the candidate contents/marker, and prove runtime/HTTP before switching public traffic.
- Any `copy-*` or `incomplete-*` residue, malformed pair name, orphan candidate, or orphan received archive blocks a new consume and needs inspection. Nothing here auto-deletes, overwrites, quarantines, or activates it. A failed preflight leaves the inbox occupied. Rejection/quarantine and retention need separate reviewed work; do not clear files by hand without a recorded recovery procedure.

## Review and verification

- Claude read-only first pass found no blocking code defect and three important items: stale task scope/documentation, orphan pair recovery, and provenance of the approved digest. The two contract points are recorded above; orphan-pair refusal and tests were added after the first pass. Targeted re-review closed I-1/I-2/I-3. Its documentation finding N-1 was corrected in the verification log and closed in a second targeted read-only check. This is not live-use acceptance.
- Local Windows PHP 8.5 test results are recorded in `docs/03-delivery/VERIFICATION.md`. Linux PHP 8.4 CI, crash interruption, and staging path/mode checks remain required before any live use.
- Power loss may leave a candidate without a received archive because parent directories are not fsynced. The next consume now refuses that orphan. The shared `caesar` UID is not an isolation boundary against another same-account process. A future caller must never point the private root into the web root.
- External SSH transport and pinned-host authentication now work through the current `ProTUN` route. The upload-only gate acknowledged the approved S-01 bundle as `received-not-activated` with SHA256 `b7f3d399beaba1cc69404814ad8815f772e01cb1556c6ae84b915a34d148567d`. This does not prove the inbox has been consumed or that Laravel is running. S-01 is not complete.

