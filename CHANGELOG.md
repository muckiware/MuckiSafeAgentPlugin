# Changelog

All notable changes to this project are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/).

## [0.12.0]

- Requires `muckiware/facility-plugin` >= 0.15.0 (external repository locations SFTP and S3).
- `/host` source guard: for repositories with `location_type` `sftp` or `s3` the repository path is a
  remote path or bucket prefix and may start with `/host`. The location comes from the payload, on
  updates without `location_type` from the stored row; unknown values count as local. Restore and
  dump paths below `/host` stay forbidden for every location.
- System backup, mode "link": a Facility repository on an SFTP server or in an S3 bucket is rejected
  with the new error code `MUWA_AGENT_SYSTEM_BACKUP_LINK_REMOTE_REPOSITORY`; the link dropdown in the
  administration lists only local repositories.

## [0.11.0]

- Setup wizard: new built-in template "Time Machine" for the Time Machine target of the MuckiSafe
  stack (`docker-compose.timemachine.yml`). The `pre` action stops the Samba container and checks
  the backup folder, the `finally` action starts the container again, so restic never reads a disk
  image while a Mac writes to it. Needs agent 0.9.0 or later in mode `capability` (recommended) and
  0.7.0 or later in mode `acl`; unreadable files are reported as gaps from agent 0.9.0 on.
- New migration `Migration1798502400AddTimeMachineSetupTemplate` adds the template to existing
  installations and refreshes the other built-in templates. An own template with the technical name
  `timemachine` stays untouched; the built-in one is then not added.

## [0.10.1]

- Setup wizard, step 6: in mode `capability` the button now reads "Check access" as in the setup
  list. It said "Set read access now", although the job only checks the access and never changes
  permissions on the host. The hint below no longer asks to select the folder by hand (the wizard
  writes the sources itself), and the button is also shown for setups without a "grant read access"
  folder, because the check covers every folder. Mode `acl` is unchanged.
- Action list: the context menu entry "Set read access now" is no longer offered for actions of a
  setup. They set or check read access through the jobs of the setup; the entry is meant for
  manually created actions.
- Action list: "No actions have been created yet" is no longer shown below a filled list.

## [0.10.0]

- Runs & jobs list: new context menu entry "Delete" for finished runs (new role
  `muwa_agent.deleter`, privilege `muwa_agent.run_delete`). Deleting removes the run together with
  its jobs and their failure tails. Rejected while the run is still running or has queued or
  running jobs. New route `DELETE /api/_action/muwa/agent/run/{id}`.
- Agent list: new context menu entry "Delete" for revoked agents (`muwa_agent.revoke` privilege).
  Deleting removes the agent together with its finished job history; setups bound to the agent lose
  their binding. Rejected while repository hooks still target the agent or jobs are queued or
  running. New route `DELETE /api/_action/muwa/agent/{id}`.
- Action list: new context menu entry "Set read access now" for manually created actions (executor
  privilege). The dialog is pre-filled with the action's `filesystem.acl.read` steps; grants (path
  alias, principal alias, optional relative path, `widenMode`) can be changed, added or removed.
  The aliases must exist in the host policy. The server stores the grants as derived action
  `read-access-<action id>` (reused on every start) and runs it as a prepare job on the chosen
  agent, like "Set read access now" of the setup wizard. New route
  `POST /api/_action/muwa/agent/action/{id}/read-access`; the status is polled through the existing
  prepare job route.
- Template builder: "1. Runs as?" gets a third option "No service control (folders only)"
  (blueprint `runtime.kind: none`). Such a template only grants read access to its folders and
  backs them up; the wizard asks for neither a unit nor a container name. The blueprint validator
  rejects `stopDuringBackup: true`, `defaultUnit`, a database engine other than `none` and a
  `containerCommand` for this runtime; a health check with phase `post` stays allowed. The builder
  hides the stop option and the database and command cards for it.

## [0.9.0]

Plugin and agent 0.9.0 are released together. Update order: plugin update, `bin/console
cache:clear`, then the agent on the host right away. Between the plugin and the agent update, setup
backups fail with `action_rejected` (an agent older than 0.9.0 does not know `widenMode`); the setup
list marks such setups with "Agent too old". Updating the agent first would be worse: private data
would be silently missing from the backups.

- Setups get a read mode, `capability` or `acl`, decided by the plugin (the user cannot force it).
  `capability` applies when the setup is marked "same host", `/host` is mounted in the MuckiSafe
  container, `CAP_DAC_READ_SEARCH` is in its bounding set and `NoNewPrivs` is 0; otherwise `acl`
  (fallback). In mode `capability` the setup generates no `filesystem.acl.read` steps, adds its
  sources as `/host<path>` to the bound Facility repository (own entries are tracked by id and
  replaced on the next save) and the policy checks carry the new key `readCapability:
  dacReadSearch`, so `filesystem.assert-readable` proves the access restic really has. A backup
  no longer changes the permissions of private files on the host. The "Set read access now"
  button becomes "Check access". A setup in mode `capability` is switched back to `acl` when the
  conditions no longer hold (`readModeDowngraded`); the status check warns about it.
- Agent `filesystem.acl.read` no longer widens visible permissions: an object whose visible mode
  (group bits = ACL mask) would change is skipped when the principal cannot read it anyway, and
  reported with count and the first 50 paths (also on failure). New optional step fields
  `widenMode` (`true` restores the behaviour up to 0.8.x) and `dryRun` (decides, writes nothing).
  Regular files now only get read (no `x`) from `acl.read`; directories keep read and search.
- New agent primitive `filesystem.acl.revoke` (additive in DSL v1, capability reported in the
  heartbeat): takes back the principal's `user:<uid>` entries and restores the visible group bits
  (for example a private key is `0600` again), keeps other named entries, supports `dryRun`.
  A revoke never widens: the group bits become `group::` AND the old mask (with other named
  entries: the recomputed mask AND the old mask), so a mode narrowed by hand stays narrowed.
- Setup maintenance jobs (job kind `prepare`): "Check access"/"Set read access now", gap check
  (dry run), revoke preview and "Take back read access". Each setup gets generated actions
  `setup-<short name>-<purpose>`; they count as setup-owned for the delete guard. The error code
  `prepare_not_available` is replaced by `maintenance_not_available`; an agent older than 0.9.0
  gets `agent_outdated` before any write.
- Existing setups can be switched to `capability` in one step (admin, conversion dialog): the
  setup is recompiled, existing backup paths of the bound repository that equal a source folder
  (override convention `<path>:<path>:ro`) are preselected for replacement by `/host<path>`, and
  "Take back read access" is offered right after. Hint: restic groups snapshots by host and
  paths, so `/host` paths start a new snapshot group and the first run reads everything anew; the
  old group is no longer thinned out by forget and can be cleaned up once by hand.
- Grandfathering: existing setups keep their widening behaviour (`widenMode` is set per folder;
  the wizard pre-fills it as `true` for setups saved before 0.9.0). Widening is an opt-in per
  folder in step "Options" ("Allow widening visible permissions"). The setup list shows a read
  mode badge, "can be converted" and, for `acl` setups, the gap badge from the last run
  (warning status on the agent run).
- Legacy protection runs on plugin update (`postUpdate`) and on activate, idempotently and without
  a version gate, and sets `widenMode` for every folder of unprotected setups. New console command
  `bin/console muwa:agent:setup:protect` repeats it (for example if the update failed because of an
  old container cache or the Facility plugin was unavailable); the status shows the number of
  unprotected setups.
- Saving a setup in mode `capability` requires the privilege `muwa_agent.system_backup` when it
  writes new `/host` sources into a Facility repository (first binding, another repository or
  changed source paths); renaming and options do not. The `/host` source guard accepts those
  writes only from the setup (marked write context) and compares the paths against the setup's
  own stored sources.
- A save that would switch a `capability` setup with own `/host` sources back to `acl` stops
  before any write with `409 read_mode_downgrade` (`repositoryId`, `sources`); the wizard lists the
  sources and saves again with `confirmDowngrade: true` once confirmed.
- Setup values: folder and dump paths longer than 255 bytes are field errors (`422`) instead of a
  server error.
- New admin route `GET /api/_action/muwa/agent/setup/read-access` (privilege
  `muwa_agent.viewer`): read modes, convertible setups, the recorded gaps, `unprotected` (no
  `widenMode` yet) and `agentOutdated` (bound agent without `filesystem.acl.revoke`) of all setups;
  the setup list shows both as warning badges. The run list shows the read gaps of each run.
- Setup list: "Check access" (mode `capability`) and "Take back read access" are offered also for
  setups without a folder with read access (for example Paperless).
- Schema (migration `1796600000`): `muwa_agent_setup.read_mode` (default `acl`),
  `backup_path_ids` and `maintenance_action_ids`; `muwa_agent_job.step_reports` (counts and
  truncated path lists per step, also for failed steps) and `muwa_agent_backup_run.read_gap_count`
  (gap warning of a run, clamped to 2147483647). Step reports are part of the shared protocol
  fixtures; the agent sends at most 50 paths per report and 200 over all reports of a job.
- Examples (`examples/actions/*`) now set `"widenMode": true` on their `filesystem.acl.read`
  steps, because they check private data with `assert-readable`. New setups should use mode
  `capability` instead.
- The agent's systemd unit now has `CAP_FSETID` in its `CapabilityBoundingSet`, so an ACL or mode
  change by `filesystem.acl.read`/`filesystem.acl.revoke` on a directory of a foreign group keeps
  its setgid bit (`g+s`; up to 0.8.x it could be cleared). Fixed only once the unit is installed
  anew: rerun `install.sh` on the host (the agent update via `install.sh` does this).

## [0.8.3]

- Actions list: "Delete" in the context menu is now active for `muwa_agent.editor`. The new route
  `DELETE /api/_action/muwa/agent/action/{id}` deletes an action only while no repository hook, no
  job and no setup (phase or prepare action) references it; otherwise it answers `409
  action_in_use` with the references in `fields` (`repositoryHooks`, `jobs`, `setups`) and the
  admin shows them. Setups still only deactivate their actions; the generic DAL API stays
  read-only for actions.
- Template builder, step "4. Folders": more hint text explaining that key and label only define
  placeholders; the concrete path on the server is entered for each placeholder when an
  application is set up.

## [0.8.2]

- Setup wizard, step "Options": "Maximum entries in …" is now shown for every recursive folder, not
  only for folders the template marks as "large folder tree". A setup keeps its own copy of the
  template, so the mark could not be added later and a folder with more than 100,000 entries
  ("walk limit exceeded" from `filesystem.acl.read`) could not be fixed in the admin. The hint names
  the default, the maximum and a command to count the entries.
- Fix setup wizard step 6: the button "Set read access now" and the hint below it no longer
  overlap.

## [0.8.1]

- Agent `filesystem.acl.read`: a hard-linked regular file below the path no longer aborts the step
  when the backup user can already read it (mode bits, an existing ACL entry or the owning group,
  evaluated like the kernel's POSIX ACL check). Its ACL is still never changed, because it would
  also apply to the file's other names. A hard-linked file the backup user cannot read still fails
  the step, now with `refusing to change the ACL of a hard-linked file the principal cannot read`.
  Applies both to "Set read access now" and to the regular backup hooks. Typical trigger: Python
  packages hard-linked by `uv` inside a container volume.

## [0.8.0]

- Setup: "Set read access now" ("Leserechte jetzt setzen") in the setup list and in wizard step 6.
  Sends the chosen agent one job that only sets the read ACLs (`filesystem.acl.read`) and verifies
  them (`filesystem.assert-readable`) for the folders marked "grant read access". It needs no
  backup run and no Facility repository, so the folders become selectable in the Facility folder
  browser before the first backup. Requires the privilege `muwa_agent.executor`; rejected while the
  agent has any open job (`agent_busy`), while a prepare job of the setup runs or a rollback is
  active. The dialog keeps polling through short network errors, and "Agent not reachable?" shows
  only after the setup's time budget (default timeout, 600 s by default) has elapsed. Each setup gets a generated action `setup-<short name>-prepare` (never a hook).
- Schema: `muwa_agent_job.kind` (`hook` or `prepare`), `backup_run_id` and
  `facility_repository_id` are nullable for prepare jobs (consistency enforced by triggers),
  new column `muwa_agent_setup.prepare_action_id`.
- Agent unchanged: prepare jobs reach it as phase `pre`, agent 0.7.0 is sufficient.
- Fix setup wizard: a field error from the server ("Value is missing or invalid.", e.g. at
  "Application container") now disappears as soon as the field is edited instead of staying until
  the next "Next"/"Back".

## [0.7.0]

- Action primitive `docker.container.control` (agent 0.7.0): stops, starts or restarts one Docker
  container by alias and verifies its state with `docker container inspect` (still stopped two
  seconds after a stop; running and optionally `healthy` after a start). Only containers with a
  `control` block in the policy (`stopTimeoutSeconds`, `startTimeoutSeconds`, optional
  `waitHealthy`) can be controlled. New step result codes `container_stop_failed` and
  `container_start_failed`. The DSL stays `version: 1`; hooks require the agent capability.
- Setup wizard: "Stop the application container during the backup" for Docker services. The app
  container is stopped in `pre` (after its own container command, before the dump of a separate
  database container) and started in `finally`; the host commands check the agent version and the
  container's restart policy.
- Examples `examples/actions/nextcloud-app-stop.json` and `nextcloud-app-stop-finally.json`; the
  Nextcloud example policy releases its app container for control.
- Admin overview page and `docs/configuration-guide.md` describe eight primitives, including
  `docker.container.control`.

## [0.6.0]

### Added

- Setup wizard: admin tab "Mucki Agent > Setups" (setups and templates). The wizard guides from a
  template (Nextcloud, Bitwarden, Immich, Jellyfin, Paperless-ngx, database folders, or your own)
  to the generated host policy YAML, the matching actions and, optionally, the repository hooks.
  New tables `muwa_agent_setup` and `muwa_agent_setup_template`, API
  `/api/_action/muwa/agent/setup` (preview, save, delete, policy download, template CRUD,
  export/import, blueprint validation), the template builder and the notice on the action detail
  page "managed by setup X".
- Reopening a setup shows a line diff of the generated YAML against the stored state and tells
  whether `install.sh` must be rerun (paths or destinations changed) or a reload is enough.
  Deselected steps (for example the health check) deactivate their action and remove their hook;
  actions are never deleted.
- System backup: folder browser on every path field of the setup form. Repository and restore
  path reuse the Facility path field (container view); the custom host path browses the host
  mount in host view (`/etc` instead of `/host/etc`) via the new route
  `POST /api/_action/muwa/agent/system-backup/host-directories` (privilege
  `muwa_agent.system_backup`, read-only, confined to `/host`; symlinks resolving outside the host
  mount are listed but not browsable).
- Users with only `muwa_agent.system_backup` may use the Facility folder browser on these fields
  (the role already bundles `muwa_backup_repository:update`, which the Facility route checks).
- The path fields block what the server rejects: `/` as host path, and `/` or anything at or
  below `/host` as repository or restore path. They show a warning, refuse "Choose folder" and
  keep "Set up" disabled.
- Step-by-step guide for backing up the host's `/etc`: `docs/host-system-backup/setup-etc.md`.

### Changed

- The policy section `containers` accepts the optional `control` block. Agents before 0.7.0
  reject it: update the agent before the policy (`docs/rollout-runbook.md`).

## [0.5.0] - 2026-12-03

### Added

- Host system backup: admin tab "Mucki Agent > Systemsicherung" with the modes new, takeover and
  link, API `/api/_action/muwa/agent/system-backup` (state, setup, toggle, probe, reapply,
  release), table `muwa_agent_system_backup` (no foreign key to Facility), privilege
  `muwa_agent.system_backup`, plugin configuration `systemBackupEnabled` (default off).
- Guard: Facility backups with paths reaching `/host` are rejected unless they are system backups
  (`MUWA_AGENT_HOST_SOURCE_FORBIDDEN`).
- Switch that remembers each backup's active and schedule state and restores it; probe of the
  host mount.

### Changed

- Requires `muckiware/facility-plugin` `>=0.12.2 <1.0`. Facility 0.12.2 fixes "Start backup" doing
  nothing for repositories without exclude patterns, which includes linked and taken-over system backups.
- The integration test harness takes Facility from Packagist (newest release matching the
  requirement) unless `MUWA_TEST_FACILITY_REF` names a git ref.

## [0.4.0] - 2026-12-01

### Added

- Own main menu block "Mucki Agent" in the administration with an overview page
  (`muwa.agent.menu.overview`) that explains every tab, plus direct links to Agents, Actions,
  Repository hooks, Runs & jobs and Rollback. All entries require the `muwa_agent.viewer`
  privilege. The module stays reachable via Settings > Extensions as before.
- New plugin configuration `MuckiSafeAgentPlugin.config.showMainMenu` (default on) to switch the
  main menu block on and off globally. The block is a separate admin module `muwa-agent-menu` of
  type `core`, because the module factory rejects top-level navigation entries of `plugin`
  modules; an `sw-admin-menu` override hides it when the switch is off.
- Agent: the policy can be split into several files. Besides the central
  `/etc/mucki-agent/policy.yaml` the agent reads every `*.yaml` and `*.yml` file of the policy
  directory (new setting `agent.policyDirectory` in `config.yaml`, default
  `/etc/mucki-agent/policies`, `""` disables it) in lexical order and merges them into one policy,
  e.g. one file per project.
  - Every file is a complete policy with `version: 1`; a section may appear in several files, but
    an alias may be defined only once across all files (a duplicate is an error naming both
    files). Aliases may refer to aliases of other files.
  - Hidden files and files with other extensions are ignored (e.g. `nextcloud.yaml.disabled`
    switches a project off); a symlink or a subdirectory named `*.yaml` is an error. At most 256
    files; a missing directory counts as empty.
  - The directory must be owned by root and must not be writable by group or others; the files
    follow the same ownership and mode rules as `policy.yaml`. If any file is invalid, the whole
    policy is rejected: the agent does not start, and a reload keeps the previous policy.
  - `config validate` and `policy writable-paths` (and so the systemd drop-in written by
    `install.sh`) take the directory into account; `install.sh` creates it (`root:root 0755`).
  - New example `examples/policies/nextcloud.yaml`; `docs/configuration-guide.md` describes the
    policy directory (section 3.0) and uses it in the Nextcloud walkthrough.

### Changed

- The tabs, the toolbar with the action button and the cards of the "Mucki Agent" module (including
  the Rollback tab) use the full width of the content area instead of the default card width of
  960px.

### Fixed

- The tables in the tabs Agents, Actions, Repository hooks and Runs & jobs of the "Mucki Agent"
  module no longer run past the administration layout, so the browser no longer shows a horizontal
  scrollbar. Each table now sits in a card (`sw-card`, grid slot, `:full-page="false"`) and uses the
  full width of the content area. Cell texts and column headers wrap at word boundaries, rows grow
  with their content and the cell padding is slightly reduced, so the tables fit on smaller
  screens as well.
