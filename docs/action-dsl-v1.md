# Action DSL V1

Task 10B freezes the action envelope and the primitive shapes in
`resources/schema/action/v1/action.schema.json`. The executable validators are
`src/Service/Action/` and `agent/internal/action/`; shared acceptance, canonical
JSON and SHA-256 vectors are in `tests/Fixtures/action-dsl-v1.json`.

## Envelope and canonical bytes

An action is exactly `{version,steps}` with `version` equal to integer `1` and
1–64 ordered steps. Object keys are recursively sorted by their UTF-8 bytes;
array order is preserved. Output is compact UTF-8 JSON with Unicode and `/`
unescaped. Floats, invalid UTF-8, integers outside signed 64-bit, unknown fields
and nesting beyond 32 levels are rejected. The lowercase action hash is
`sha256(definitionCanonical)`.

The agent hashes the received canonical string before parsing, validates it, and
requires re-canonicalization to produce the exact received bytes. This also
rejects whitespace variants and duplicate-key encodings on the transport path.

Draft 2020-12 provides the portable structural layer. Its numeric data model
intentionally treats `10` and `10.0` as the same integer and has no adjacent-item
comparison for ascending arrays. The schema therefore marks these mandatory
semantic checks with `x-muwa-integerToken` and `x-muwa-strictAscending`; the
strict PHP and Go decoders/validators are the normative enforcement layer.

## Policy boundary

Action fields contain canonical policy aliases plus closed enums, bounded HTTP
statuses/retention count, one lexical relative subpath slot, and fixed V1
structural values. The action cannot select an absolute host path, URL, systemd
unit, process, raw container name, executable, UID/GID, credential, glob, shell
argument or deletion target.

In particular:

- `filesystem.assert-readable.checkAlias` resolves locally to one bounded root,
  principal and verification rule. Multiple roots require multiple steps.
- `service.control(operation=stop)` resolves its optional
  `requireEmptyCgroupAfterStop` rule from root-owned local policy. The action
  cannot disable or enable that postcondition.
- `service.wait-http.expectedStatuses` is sorted, unique and must remain a
  subset of the endpoint policy. The alias owns URL, pinned address ranges,
  redirect policy, accepted header/body conditions and response limits.
- `file.write-pipeline` and `file.retention` share a policy-bound manifest alias.
  Retention can only remove identity-matching manifest entries; it never accepts
  a caller path, glob or deletion target.
- `docker.container.exec` resolves both container and complete argv locally.
  Its required V1 `arguments` object is empty; typed arguments require a later
  schema revision.
- `filesystem.acl.read` takes a path and a principal alias, an optional
  `relativePath` and the optional booleans `widenMode` and `dryRun` (agent
  0.9.0). It adds a named entry for the principal: read for regular files
  (also executable ones), read and search for directories. It never changes
  the visible mode of an object (the group bits, which show the ACL mask):
  when the entry fits the existing group bits it is added; otherwise the
  object is left alone if the principal can already read it (directories:
  read and search), and skipped if not, a skipped directory with its whole
  subtree. `widenMode: true` allows widening the mask as up to 0.8.x
  instead. `dryRun: true` decides the same but writes nothing. The step reports visited, changed (or, in a dry run,
  would-change), skipped and, with `widenMode`, mode-changed counts plus
  the first 50 skipped paths relative to the alias root (a trailing `/`
  marks a skipped subtree), also when it fails.
- `filesystem.acl.revoke` (agent 0.9.0) takes the same fields as
  `filesystem.acl.read` except `widenMode`: a path and a principal alias, an
  optional `relativePath` and the optional boolean `dryRun`. It takes back
  the principal's read grants with the same walker and limits, but never
  skips a subtree: it removes the named entry `user:<principal-uid>` from
  every directory and regular file. Without other named entries the access
  ACL is removed and the visible group bits fall back to the owning group
  (e.g. a private key is `0600` again); otherwise the mask is recomputed as
  the union of the owning group and the named entries, like `setfacl -x`.
  A revoke never widens: the new group bits (or the new mask) are limited by
  the old mask, i.e. group bits = `group::` AND old mask, so a mode narrowed
  by hand after the grant (e.g. `chmod 0700`) stays narrowed.
  Symlinks, special files, hard-linked files and default ACLs stay
  unchanged. `dryRun: true` decides the same but writes nothing. The step
  reports visited, changed (or would-change), mode-changed, foreign-kept
  (other named entries kept) and skipped (hard-linked files that keep the
  entry) counts plus the first 50 paths whose visible mode changed, also
  when it fails. An entry set by hand for the same uid is removed as well.
  Over all step reports of one job the agent sends at most 200 paths (the
  counts stay complete).
- `docker.container.control` takes a container alias and the closed
  `start`/`stop`/`restart` operation. Timeouts and the health condition come
  only from the alias' policy `control` block, whose absence forbids the step.

## Additive primitives

V1 started with seven primitives; `docker.container.control` (agent 0.7.0)
is the first addition, `filesystem.acl.revoke` (agent 0.9.0) the second.
The envelope stays `version: 1`: an additive primitive
cannot change the meaning of an existing action, and an agent that does not
know it never receives it. The agent reports its primitives as heartbeat
capabilities, the server derives `requiredCapabilities` from the steps, and a
hook can only be assigned to an agent whose capabilities cover them
(`capability_missing`). An older agent would also reject the unknown primitive
when validating the job.

## Parameters

None of the four Task-10A reference services needs caller-controlled values.
V1 therefore accepts only an empty parameter object. Any future runtime value
requires a typed parameter-schema revision instead of weakening V1.

## Covered reference actions

The shared fixtures contain valid pre/post/finally definitions for Bitwarden,
Jellyfin, Immich and Paperless. Negative cases cover unknown versions and
fields, generic shell execution, raw paths, container/executable smuggling,
numeric principals, caller globs, caller HTTP statuses, caller cgroup policy,
unmanifested retention selectors, floats and free transform text.
