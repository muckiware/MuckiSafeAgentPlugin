# MuckiSafeAgentPlugin

Composer package: `muckiware/mucki-safe-agent-plugin`

Optional Shopware 6 plugin that provides the **agent control plane** for
MuckiSafe: provisioning and supervision of host agents, declarative actions
and parameter schemas, Facility repository hooks, backup runs, job queue,
agent API, wakeup files and its own administration, ACL and audit.

`MuckiFacilityPlugin` stays the general backup plugin — all agent
functionality lives here. The PHP plugin and the Go agent (`agent/`) share
this repository but are built and released separately; Shopware installations
never need a Go toolchain.

* Configuring a service (policy and actions, with a worked example): `docs/configuration-guide.md`
* Design document: `docs/design.md`
* Normative implementation contract: `docs/implementation-plan.md`
* Staged production rollout and controlled rollback: `docs/rollout-runbook.md`
* Changes per version: [CHANGELOG.md](CHANGELOG.md)

## Facility dependency

| Requirement | Enforced by |
|---|---|
| Plugin activation requires an installed, **active** `MuckiFacilityPlugin` >= `0.15.0` (the neutral `BackupFinishedEvent`, backup exclude patterns and the fix for starting backups of repositories without exclude patterns) | Shopware requirement validation on the composer requirement `muckiware/facility-plugin: >=0.15.0 <1.0` **plus** the `FacilityDependencyGuard` inside `MuckiSafeAgentPlugin::activate()` |
| Facility must not be removed while this plugin is installed | Composer dependency graph (`composer remove muckiware/facility-plugin` fails) |
| Facility must be deactivated/uninstalled **after** this plugin | Shopware refuses deactivation/uninstallation of Facility while this plugin is active (`FRAMEWORK__PLUGIN_HAS_DEPENDANTS`) |

**Documented lifecycle:** deactivate/uninstall `MuckiSafeAgentPlugin`
first, then `MuckiFacilityPlugin`. Reverse the order to install.

### Fail-closed state `facility_unavailable`

If Facility ends up inactive despite the protections above (for example
through a direct database change), the agent administration, API and
subscribers fail closed into the state `facility_unavailable`
(`FacilityDependencyGuard::STATE_FACILITY_UNAVAILABLE`): no new jobs are
created, a health error is shown, existing jobs are never deleted.

```php
// Service tag-free usage — the guard is registered as its class name.
$guard = $container->get(\MuckiSafeAgentPlugin\Service\Plugin\FacilityDependencyGuard::class);

if (!$guard->isFacilityAvailable()) {
    // fail closed — see FacilityDependencyException::getReason() for details
    $guard->assertFacilityActive(); // throws FacilityDependencyException
}
```

## Administration main menu

Besides Settings -> Extensions -> Mucki Agent, the plugin adds its own main
menu block **Mucki Agent** with an overview page (`muwa.agent.menu.overview`)
that explains every tab, plus direct links to Agents, Actions, Repository
hooks, Runs & jobs and Rollback. All entries require `muwa_agent.viewer`.

The block is switched on and off globally in the plugin configuration
(`MuckiSafeAgentPlugin.config.showMainMenu`, default on). The admin module
`muwa-agent-menu` is of type `core`, because the module factory rejects
top-level navigation entries of `plugin` modules; an `sw-admin-menu`
override hides the block when the switch is off.

Finished runs can be deleted from the Runs & jobs list through the context
menu entry "Delete" (role `muwa_agent.deleter`, privilege
`muwa_agent.run_delete`, route `DELETE /api/_action/muwa/agent/run/{id}`).
The run's jobs are deleted with it. Running runs and runs with queued or
running jobs are rejected.

The lists in the tabs Agents, Actions, Repository hooks and Runs & jobs sit
in cards that use the full width of the content area; long cell texts wrap
instead of widening the page.

## Host agent policy

The Go agent only resolves aliases defined in its local, root-owned policy.
Besides the central `/etc/mucki-agent/policy.yaml` it reads every `*.yaml`
and `*.yml` file of the policy directory and merges them into one policy,
so each project can get its own file:

```
/etc/mucki-agent/policy.yaml               # shared entries or just `version: 1`
/etc/mucki-agent/policies/immich.yaml      # everything Immich needs
/etc/mucki-agent/policies/nextcloud.yaml   # everything Nextcloud needs
```

* The directory is set with `agent.policyDirectory` in `config.yaml`
  (default `/etc/mucki-agent/policies`, `""` disables it); `install.sh`
  creates it as `root:root 0755`.
* Every file is a complete policy with `version: 1`. A section may appear in
  several files, but an alias may be defined only once across all files.
* Hidden files and other extensions are ignored, so renaming a file to
  `nextcloud.yaml.disabled` switches that project off.
* If any file is invalid, the whole policy is rejected: the agent does not
  start, and a reload keeps the previous policy.
* Rerun `install.sh` after adding paths or destinations, so the systemd
  drop-in with the writable paths is regenerated from all policy files.

Details, ownership and mode rules: `docs/configuration-guide.md`
(section 3.0); example project file: `examples/policies/nextcloud.yaml`.

## Setup wizard

The tab **Mucki Agent > Setups** sets up the host-agent preparation of a service (database dump,
readable folders, stopped service or app container, health check) without writing YAML or JSON by hand. Pick a
template (Nextcloud, Bitwarden, Immich, Jellyfin, Paperless-ngx, Time Machine, database folders) or
build your own in the builder, answer the questions for your host and let the wizard generate:

* the host **policy YAML** (`<short name>.yaml` for `/etc/mucki-agent/policies/`), shown as a
  preview and downloadable;
* one **action** per phase (`pre`, `post`, `finally`) named after the short name;
* optionally the **repository hooks** (step 6), if a Facility repository and an agent host are
  selected.

Rules to know:

* **One Facility repository per service.** The hooks of a setup are bound to one repository;
  a repository that already has hooks for a phase, or legacy pre/post commands, is rejected.
* **Actions are deactivated, never deleted.** Deselecting a step (for example the health check) and
  saving again deactivates the action of that phase and removes its hook.
* **Deleting an action by hand.** In the Actions list, "Delete" in the context menu (role
  `muwa_agent.editor`) removes an action for good, but only while nothing references it: no
  repository hook, no job (the run history keeps its action) and no setup (phase or prepare
  action). This is checked on deletion; an action in use is kept and the message names what still
  uses it — deactivate it instead. Typical candidates are the deactivated actions of deleted setups
  that never ran.
* **Deleting a setup** removes its repository hooks and deactivates its actions (they are kept,
  not deleted). A hook that was meanwhile re-pointed to another action in the hook dialog is no
  longer the setup's and stays untouched. The policy file on the host is not removed by the shop;
  the delete dialog shows the command to run there,
  `sudo rm /etc/mucki-agent/policies/<short name>.yaml` (then reload the agent with
  `sudo systemctl reload mucki-agent`).
* **Stopping a Docker app.** With "Stop the application container during the backup" the
  `pre` action stops the app container with `docker.container.control` and the `finally` action
  starts it again; the policy releases only that container (`control` block). This needs agent
  0.7.0 or later: update the agent first, a hook on an older agent is refused
  (`capability_missing`). The host commands show how to check the container's restart policy;
  `always` would restart it during the backup when the Docker daemon restarts.
* **Time Machine.** The template backs up the Time Machine target of the MuckiSafe stack
  (`docker-compose.timemachine.yml`). Enter only the Samba container `timemachine` (usually
  `muckisafe-timemachine-1`), never `app`, `scheduler` or `db`: stopping one of those aborts the
  backup itself. Use read mode `capability` (agent on the same host as MuckiSafe, agent 0.9.0 or
  later): Samba resets the user folders to `0700` on every start, so ACLs do not hold there and
  the backup would stay incomplete. Do not add the folder as a host system backup as well. Schedule
  the backup at night: the Macs cannot back up while the container is stopped, and a running Mac
  backup is aborted.
* **Host commands.** The result step lists the commands to run on the host (dump directory,
  credentials file, count entries, agent version and restart policy, install, sources). After the first setup or after changed paths
  or destinations, rerun `install.sh` (it regenerates the systemd drop-in with the writable
  paths); if only values inside existing paths changed, a policy reload is enough. The wizard
  tells which one applies.
* **Setting read access before the first backup.** A host folder that `www-data` cannot read yet
  is greyed out in the Facility folder browser, and a hook needs a finished repository. So, after
  installing the policy on the host (`sudo ./install.sh` or `sudo systemctl reload mucki-agent`),
  use **Set read access now** (context menu of the setup, or wizard step 6; needs the privilege
  `muwa_agent.executor` and at least one folder with "grant read access"). Choose the agent and
  wait for the result; the job only sets the ACLs and checks readability, without a backup run.
  Then pick the folder in the Facility repository and assign the hooks (step 6). Messages: "Is the
  current policy installed on the host and reloaded?" (policy or alias unknown), "Agent not
  reachable?" and "Agent is busy right now, please try again later." (agent has an open job).
  "Agent not reachable?" appears only after the setup's time budget (its default timeout, 600
  seconds by default) has run out, so do not abort early; the modal keeps polling and survives
  short network errors. Repeatable after policy changes. Needs agent 0.7.0 or later.
* **Folder browser only with "same host".** The host folder browser appears only when you confirm
  that the shop runs on the same host as the data and you have the privilege
  `muwa_agent.system_backup`; otherwise paths are typed in.
* **No passwords.** The wizard never asks for one. Database access uses a credentials file on the
  host; the printed commands contain a placeholder for the password that you replace yourself.
  If its `secrets` directory (next to the dump directory) lies inside a backed-up folder, the
  commands add a warning: move it outside, or the credentials end up in the backup.
* **Do not edit the generated YAML by hand** if you want to keep using the setup. The shop never
  touches the file on the host, but the wizard generates the file from its stored values only:
  manual changes are lost as soon as the next downloaded file of the setup is installed. The
  generated actions, in contrast, are overwritten by the next save of the setup (the action
  detail page of a managed action says so). Adapt values in the wizard or use your own template
  instead.

### Read modes: capability (default) and ACL (fallback)

Since 0.9.0 every setup has a read mode, shown as a badge in the setup list and in step "Options".
The plugin decides it; it cannot be forced.

* **`capability`**: used when the setup is marked "same host", `/host` is mounted in the MuckiSafe
  container, `CAP_DAC_READ_SEARCH` is in its bounding set and `NoNewPrivs` is 0. restic then reads
  every file without ACLs. The setup generates no `filesystem.acl.read` steps, writes its folders
  as `/host<path>` sources into the bound Facility repository (no per-service override mounts
  needed) and the policy checks carry `readCapability: dacReadSearch`, so
  `filesystem.assert-readable` checks the way restic reads. A backup never changes permissions on
  the host. The button "Set read access now" is then "Check access". Writing new `/host` sources
  needs the privilege `muwa_agent.system_backup`.
* **`acl`** (fallback, for example an agent on another host or a container without the
  capability): `filesystem.acl.read` sets a read ACL entry for the backup user, but since 0.9.0 it
  no longer widens visible permissions. Objects whose mode would change are skipped when the
  backup user cannot read them and are reported as gaps (count plus the first 50 paths). Per
  folder, "Allow widening visible permissions" (`widenMode`) restores the old behaviour. Use the
  gap check (dry run) before the first backup.
* **Taking back grants.** "Take back read access" (`filesystem.acl.revoke`, with preview) removes
  the entries the agent set and restores the visible permissions (a private key is `0600` again).
* **Converting.** An `acl` setup whose conditions are met shows "can be converted" and is
  switched in one dialog, which also offers to replace override paths in the repository by
  `/host` paths. restic groups snapshots by host and paths: `/host` paths start a new snapshot
  group, the first run reads everything anew and the old group is no longer thinned out by forget;
  clean it up once by hand.
* **Existing setups keep their behaviour** (`widenMode` is set for all folders on update and on
  activation). If that protection did not run (for example after a failed update), the setup list
  shows "Update protection missing"; run `bin/console muwa:agent:setup:protect`.
* **Falling back to `acl`.** When the conditions of a `capability` setup no longer hold, saving it
  switches it back to `acl` and removes its `/host` sources from the repository. If it has such
  sources, the save first answers `409 read_mode_downgrade` with the sources and the wizard asks
  for confirmation (then check the repository's backup paths and override mounts). Saving a
  `capability` setup needs `muwa_agent.system_backup` only when it writes new `/host` paths (first
  binding, another repository, changed source folders); renaming or options do not.

**Secrets and owners that run `chmod` themselves.** In mode `acl`, widening or the ACL mask can
break private keys (OpenSSH rejects keys readable by the group) and an owner's own `chmod` resets
the mask, which makes the grant ineffective. Back up folders with secrets, or with owners that
change permissions themselves (for example Hermes), only in mode `capability`. New setups should
prefer `capability`; `acl` is a fallback.

**Deployment order.** Update the plugin, run `bin/console cache:clear`, then update the agent on
the host right away, then install the changed policy. If the legacy protection failed, run
`bin/console muwa:agent:setup:protect`.

* Between the plugin and the agent update, setup backups fail with `action_rejected`: the setup
  actions now carry `widenMode`, which an agent older than 0.9.0 does not know. The setup list
  shows "Agent too old" for setups whose bound agent lacks `filesystem.acl.revoke`. Update the
  agent immediately after the plugin. Updating the agent first would be worse: the old actions
  without `widenMode` would then silently skip private data.
* An old agent fails in three ways: maintenance jobs (check access, gap check, revoke) are refused
  by the plugin with `agent_outdated` before anything is written; pre hooks (and every other
  action with `widenMode` or `acl.revoke`) fail on the agent with `action_rejected`; a policy with
  `readCapability` (mode `capability`) is rejected by the old agent when it loads the policy.
* The systemd unit gained `CAP_FSETID` (keeps the setgid bit of directories when ACLs change);
  it only takes effect when the unit is installed anew, so update the agent with `install.sh`.

The step-by-step meaning of the policy and action fields is explained in
`docs/configuration-guide.md`.

## Host system backup

The tab **Mucki Agent > Systemsicherung** backs up the host's `/etc` and `/var` (and further
host paths) with MuckiSafe: it creates or adopts the matching Facility backup repositories and
schedules. The operator-side setup (compose, capability) is described in the MuckiSafe guide;
see also `docs/host-system-backup/README.md`, which links the guide.

### Requirements

* MuckiSafe compose with the host mount at `/host` (read-only) and `cap_add: DAC_READ_SEARCH`
  for the restic binary. Without the mount the tab reports "not mounted" and refuses to switch on.
* `muckiware/facility-plugin` >= 0.15.0.
* A `tmpfs` over `/host/run` (part of the MuckiSafe compose) masks the host's Docker/containerd
  sockets.
* Docker Engine >= 25 recommended: it makes read-only binds recursive automatically
  (kernel >= 5.12); older engines leave sub-mounts writable as far as file permissions allow.

### The tab and its three modes

For each source (`/etc`, `/var`, further paths) the tab offers:

* **New** - creates a Facility repository (name `Host <path>`, backup path `/host<path>`,
  type `noneDatabase`, retention 7/4/6/0, schedule in UTC) with the given repository path,
  password and restore path.
* **Takeover** - adopts an existing restic repository (password is verified; on failure nothing
  is stored and the Facility error is shown).
* **Link** - links an existing Facility repository without changing it.

Further host paths must not be `/proc`, `/sys`, `/dev`, `/run` or below. For `/var` and further
paths, the host sources of the repository and restore mounts are excluded when they lie at or
below the backed-up path.

Presets (excludes, retention, schedule) are written **only** on setup, takeover and
"reapply defaults"; later changes made in Facility are never overwritten by the plugin.
The statistics of the last run and a probe of the host mount are shown per set.

### Privilege

Viewing the tab and its state (`GET /api/_action/muwa/agent/system-backup`) needs
`muwa_agent.viewer`. All actions (setup, switch, probe, reapply, release) need
`muwa_agent.system_backup`, which bundles `muwa_backup_repository:create` and `:update` and
depends on `muwa_agent.viewer`.

### `/host` source guard

Only system backups may have backup paths that reach `/host`. This includes `/host` itself and
everything below it, `/` (an ancestor of `/host`) and relative paths (fail-closed; `/hostfoo`
is allowed). Any other Facility backup (UI or API) containing such a path is rejected with
`MUWA_AGENT_HOST_SOURCE_FORBIDDEN`. New repositories need the plugin's provisioning context;
an existing repository may keep `/host` backup paths only while it is linked as a system backup.

Facility repositories on an SFTP server or in an S3 bucket (`location_type` `sftp`/`s3`, Facility 0.15.0+)
have a remote path or bucket prefix as repository path, not a folder of this host: for them the
repository path may start with `/host` (the guard reads the location from the payload, or from the
stored row on updates without `location_type`; unknown values count as local). Restore and dump
paths stay forbidden for every location. System backups read `/host` and need a local repository, so
linking a remote repository fails with `MUWA_AGENT_SYSTEM_BACKUP_LINK_REMOTE_REPOSITORY` and the
link dropdown only lists local repositories.

The repository path, restore path and database dump path of **every** Facility repository (system
backups included) must not reach `/host` either: absolute paths at or below `/host` (and `/`) and
relative paths containing `..` are rejected with the same code (property paths
`/repositoryPath`, `/restorePath`, `/dbDumpPath`). Relative paths without `..` stay allowed
(Facility resolves them against the project directory).

This keeps `muwa_backup_repository:create`/`:update` from reaching host secrets. The guard only
works while this plugin is active: if the plugin is deactivated, remove the `/host` mount, the
`/host/run` tmpfs and `cap_add` from `app` and `scheduler` (e.g. with a compose override).

### Security

* Treat root in the container (entrypoint, SSH access) as root on the host. `/host/run` is
  masked to keep the Docker/containerd sockets out of reach, but root with `DAC_READ_SEARCH`
  still has broad read access to the host. Restrict SSH access accordingly.
* Facility restore (`muwa_backup_repository:restore`) and download on system backup
  repositories reveal host files. Restored files belong to UID 33 and land under the restore
  path; keep `RESTORE_REPOS_PATH` private.
* `muwa_backup_repository:execute_commands` (batch hooks run as `www-data`) also means reading
  the host via restic.
* Grant these privileges to trusted admins only.

### Switch

The switch (`MuckiSafeAgentPlugin.config.systemBackupEnabled`, default off) turns all linked
system backups on or off at once.

* Switching off remembers, per backup, whether it was active and its schedule state, then
  deactivates it. Switching on restores exactly that state.
* Backups the switch never turned off are left alone (e.g. one deliberately deactivated in
  Facility stays off).
* Changes made in Facility while the switch is off are overwritten by the remembered state on
  switching on.
* A backup set up (or whose defaults are re-applied) while the switch is off is stored with remembered
  state "on", so switching on activates it.
* A Facility repository deleted meanwhile shows as "repository missing"; switching on does not
  abort.

### Data model

Table `muwa_agent_system_backup` links a source to a Facility repository. There is **no foreign
key** to Facility (plugin contract); when a Facility repository is deleted via the DAL, the link
is cleared by a subscriber.

### Restore

System files are restored as root on the host (restic restore to an intermediate directory,
then copy back selectively). Procedure: [MuckiSafe guide, section "Wiederherstellen"](https://github.com/muckiware/MuckiSafe/blob/main/docs/host-system-backup/README.md).

### Known limitation

The exclude for the backup repository directory is derived from `/proc/self/mountinfo`. If host
`/var` is on its own partition, the repository is not found. Then add the exclude manually in
Facility, or keep `BACKUP_REPOS_PATH` outside `/var`.

## Requirements

* PHP ~8.3.0 || ~8.4.0 || ~8.5.0 with `ext-sodium`
* Shopware `~6.6.10.14 || ~6.7.6`
* `muckiware/facility-plugin` `>=0.15.0 <1.0`

## Tests

```bash
composer validate --strict
composer test:unit         # tests/Unit — mocked Shopware classes, no kernel, no database
composer test              # unit + integration (integration needs an installed Shopware, see below)
```

Unit tests run without a Shopware installation when the plugin has a
plugin-local vendor directory (`composer install` inside the plugin), or
against the vendor directory of a surrounding Shopware checkout
(`phpunit --testsuite Unit --configuration=custom/plugins/MuckiSafeAgentPlugin/phpunit.xml.dist` from the Shopware root).

### Integration test harness

DAL, migration, route and boot tests run **only** inside an installed
Shopware instance. The harness provisions it reproducibly:

```bash
tests/Integration/run-shopware.sh --shopware v6.6.10.32 --mysql 8.0
tests/Integration/run-shopware.sh --shopware v6.7.17.1 --mysql 8.4
```

It starts MySQL 8.0/8.4, checks out `shopware/production` at the supported
tag, resolves `MuckiFacilityPlugin` from Packagist (newest release matching
this plugin's requirement) or, with `MUWA_TEST_FACILITY_REF`, clones that git
ref under `custom/plugins/`, places this plugin checkout there as well, runs
`composer install`, `system:install`, `plugin:refresh`,
`plugin:install --activate` for both plugins and finally PHPUnit from the
Shopware root with this plugin's configuration.

**Execution modes** (selected automatically):

* **native** — `php` + `composer` on `PATH` (CI runner). MySQL either from a
  docker container started by the harness (ports 3380 / 3384) or from a
  pre-provisioned endpoint via `TEST_DATABASE_URL`.
* **ddev** — no host PHP (development Mac): the inner phase runs inside the
  DDEV web container via `ddev exec`; MySQL runs as a host docker container
  reachable through `host.docker.internal`.

**Environment contract** (identical in `tests/bootstrap.php`,
`tests/Integration/run-shopware.sh` and the CI workflow `php-tests.yml`):

| Variable | Meaning | Default |
|---|---|---|
| `TEST_DATABASE_URL` | `mysql://user:***@host:port/database` for the integration kernel and `system:install` | generated by the harness |
| `MUWA_TEST_WORKSPACE` | working directory for the harness checkouts | `/tmp/muwa-integration` |
| `MUWA_TEST_FACILITY_REF` | optional `MuckiFacilityPlugin` git ref, cloned under `custom/plugins/` and preferred over Packagist (e.g. an unreleased Facility); must satisfy the Facility constraint (`>=0.15.0`) | unset = newest Packagist release matching the constraint |
| `MUWA_TEST_KEEP_MYSQL` | `1` = keep the MySQL container running between runs | unset |

`--fresh` discards the cached Shopware workspace and rebuilds it from
scratch.

## Releases

Merging `main` into `release` (regular merge, no squash) releases plugin and
agent with the version from `composer.json`:

| Tag | Workflow | Release assets |
|---|---|---|
| `vX.Y.Z` | `plugin-release.yml` | `MuckiSafeAgentPlugin-vX.Y.Z.zip` (+ `.sha256`), Packagist |
| `agent-vX.Y.Z` | `agent-release.yml` | `mucki-agent-X.Y.Z-linux.tar.gz` (+ `.sha256`): static amd64/arm64 binaries, `install.sh`, `uninstall.sh`, systemd unit, example config and policy |

Both are started by `create-release.yml`. An agent release can also be
built on its own by pushing an `agent-vX.Y.Z` tag or via "Run workflow"
on `agent-release.yml` with an existing tag.

## License

MIT — see [LICENSE](LICENSE).
