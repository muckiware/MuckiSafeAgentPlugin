# Configuration guide: policy and actions

This guide explains how to prepare a backup of a self-hosted service with the
MuckiSafe host agent. It describes the two configuration files a host operator
writes, the local **policy** (`policy.yaml`, optionally split into one file
per project below `policies/`) and the **action** (JSON, DSL v1),
field by field, and walks through adding a new service from scratch, using
Nextcloud as the worked example.

> **Note:** For the common services (Nextcloud, Bitwarden, Immich, Jellyfin, Paperless-ngx,
> Time Machine and database folders) you do not have to write the policy and the actions by hand: the setup wizard
> (administration, **Mucki Agent > Setups**) generates both from a template and offers the
> repository hooks. This guide remains the reference for what the generated files contain and for
> services without a template. Generated policy files should not be edited by hand: the shop never
> touches the file on the host, but manual changes are lost as soon as the next file downloaded
> from the setup is installed.

Read it together with the shipped examples:

* `examples/policies/linux-host.yaml`: a policy for Bitwarden, Jellyfin,
  Immich and Paperless-ngx;
* `examples/policies/nextcloud.yaml`: a project file for the policy
  directory (the Nextcloud example of section 6);
* `examples/actions/*.json`: the matching actions.

> **Read access in the examples:** the examples and section 6 grant read access with ACLs
> (`filesystem.acl.read`); the Paperless-ngx example only checks it. If agent and MuckiSafe run on
> the same host, prefer the setup wizard: it uses the read mode `capability` (agent 0.9.0 or later)
> when the host meets the conditions. restic then reads with `CAP_DAC_READ_SEARCH`, and no
> permissions on the host change. See "Read modes" in `README.md`; the policy key
> `readCapability` is described in section 3.6.

The normative references remain `docs/action-dsl-v1.md`,
`resources/schema/action/v1/action.schema.json` and
`agent/internal/primitives/sections.go`. If this guide and the code ever
disagree, the code wins.

---

## 1. The model in one page

MuckiSafe (the Facility plugin) backs up directories on a schedule. Many
services need preparation before such a backup: a database dump, a stopped
service, readable file permissions. The agent does this preparation on the
host, triggered by MuckiSafe, without ever executing a shell script or a
command sent over the network.

Three pieces work together:

```
 MuckiSafe administration                 Linux host (root)
 ─────────────────────────                ─────────────────────────────────
 Action  (JSON, DSL v1)                   /etc/mucki-agent/policy.yaml
                                          + /etc/mucki-agent/policies/*.yaml
   "what to do, in which order"             "what each name means on this host"
   steps reference ALIASES only  ───────►   aliases → paths, containers, argv,
                                            units, URLs, UIDs
 Hook
   Facility repository + phase
   (pre/post/finally) + agent + action
```

* The **policy** lives on the host, is owned by root and is the *only* place
  where concrete host values appear: absolute paths, container names, command
  lines, systemd units, URLs, UIDs.
* The **action** lives in the MuckiSafe administration. It is an ordered list
  of steps. Each step names one of nine fixed **primitives** (`docker.container.control`
  needs agent 0.7.0, `filesystem.acl.revoke` agent 0.9.0) and refers to policy entries
  by **alias** (a short name like `immich-db-dumps`). An action can never
  contain a path, a command or a URL.
* A **hook** binds an action to a Facility repository, a phase (`pre`, `post`,
  `finally`) and the agent that runs it.

The split is a security boundary: whoever can edit actions in the
administration can only combine what the host's root user has allowed in the
policy, never more.

### What happens during a backup run

1. The Facility scheduler starts a backup of a repository.
2. If the repository has a `pre` hook, MuckiSafe creates a job for the agent
   and waits for it.
3. The agent fetches the job, resolves every alias in the job's action against
   its policy, and runs the steps **in order**. The first failing step stops
   the action.
4. The Facility backup runs (or is aborted, see *Fail backup on error*).
5. The `post` hook runs after the backup, the `finally` hook always runs at
   the end, even after a failure. Use `finally` to restart what `pre` stopped.

---

## 2. Where the files live

| File | Owner / mode | Purpose |
|---|---|---|
| `/etc/mucki-agent/config.yaml` | `root:root 0600` | server URL, key id, intervals, path to the policy |
| `/etc/mucki-agent/secret` | `root:root 0600` | one-time secret from provisioning |
| `/etc/mucki-agent/policy.yaml` | `root:root 0644` or stricter | **the alias policy** (central file, required) |
| `/etc/mucki-agent/policies/*.yaml`, `*.yml` | directory `root:root 0755`, files `root:root 0644` or stricter | optional further policy files, e.g. one per project (section 3.0) |
| `/var/lib/mucki-agent/state/manifests/` | root | records of files written by `file.write-pipeline` |

Every parent directory of the policy, and the policy directory itself, must
be owned by root and must not be writable by group or others; otherwise the
agent refuses to load it. The directory is set with `agent.policyDirectory`
in `config.yaml` (default `/etc/mucki-agent/policies`, `""` disables it).
`install.sh` creates it.

### File permissions in detail

The agent runs as root and executes commands on behalf of the control plane,
so it only trusts files that nobody but root can change. It reads config,
secret and policy through a descriptor walk from `/` that never follows a
symlink, and checks **every directory on the way**, not only the last one.

**Rules for every directory on the path** (`/`, `/etc`, `/etc/mucki-agent`,
`/etc/mucki-agent/policies`, `/var`, `/var/lib`, `/var/lib/mucki-agent`, …):

- a real directory, not a symlink;
- owned by root (or the user running the agent);
- not writable by group or others (`mode & 0022 == 0`). The only exception
  is a root-owned sticky directory such as `/tmp` (`1777`).

**Rules for config, secret and policy files:**

- a regular file, not a symlink, not a directory;
- owned by the user running the agent (root);
- group root (or the agent's group);
- mode not more permissive than the maximum in the table below;
- link count 1 (no hard links). An editor or a backup tool that leaves a
  hard-linked copy breaks this;
- in `policies/`, only `*.yaml` and `*.yml` files are read. A symlink or a
  subdirectory with such a name is an error, not skipped.

**Rules for the state directory** (`/var/lib/mucki-agent/state` and its
subdirectories such as `manifests/`): owned by the agent user, mode exactly
`0700` (no access at all for group or others).

Expected state as created by `install.sh`:

| Path | Owner | Mode | Maximum the agent accepts |
|---|---|---|---|
| `/`, `/etc`, `/var`, `/var/lib` | `root:root` | `0755` | no group/other write |
| `/etc/mucki-agent/` | `root:root` | `0755` | no group/other write |
| `/etc/mucki-agent/config.yaml` | `root:root` | `0600` | `0600` |
| `/etc/mucki-agent/secret` | `root:root` | `0600` | `0600` (`0400` is fine) |
| `/etc/mucki-agent/policy.yaml` | `root:root` | `0644` | `0644` |
| `/etc/mucki-agent/policies/` | `root:root` | `0755` | no group/other write |
| `/etc/mucki-agent/policies/*.yaml` | `root:root` | `0644` | `0644` |
| `/var/lib/mucki-agent/` | `root:root` | `0755` | no group/other write |
| `/var/lib/mucki-agent/state/` | `root:root` | `0700` | `0700` |
| `/var/lib/mucki-agent/wakeup/` | `root:33` | `0770` | (wakeup contract with the MuckiSafe containers, GID 33 = `www-data`) |
| `/usr/local/bin/mucki-agent` | `root:root` | `0755` | no group/other write |

#### What happens when a permission is wrong

| Situation | Effect |
|---|---|
| config, secret, policy or a directory on their path too open at **start** | the agent exits with code `78`; systemd does **not** restart it (`RestartPreventExitStatus=78`) |
| policy file or policy directory too open at **reload** (`systemctl reload`) | the reload is rejected and the previous policy stays active, the journal shows the error |
| state directory not `0700` | the job journal or a manifest cannot be opened, the affected step fails |

A stopped agent does not show up as an error of its own in the
administration. Hook jobs stay queued until their phase deadline and then
end as `timed_out`. In *Runs & jobs* this appears as
**`pre_hook_failed – Agent pre hook ended with status timed_out`** (or the
`post`/`finally` counterpart). If you see that, first check whether the
agent runs at all:

```bash
systemctl status mucki-agent          # "status=78" means: unsafe or invalid installation
journalctl -u mucki-agent -n 100 --no-pager
```

If the agent runs and has claimed the job, the hook command itself took
longer than its deadline; this is not a permission problem.

#### Checking and repairing the permissions

Show owner, group, mode and link count of everything involved:

```bash
stat -c '%U:%G %a links=%h %F %n' \
  / /etc /var /var/lib \
  /etc/mucki-agent /etc/mucki-agent/* /etc/mucki-agent/policies/* \
  /var/lib/mucki-agent /var/lib/mucki-agent/state /var/lib/mucki-agent/wakeup \
  /usr/local/bin/mucki-agent
```

Restore the expected state:

```bash
sudo chown root:root /etc && sudo chmod 0755 /etc
sudo chown -R root:root /etc/mucki-agent
sudo chmod 0755 /etc/mucki-agent /etc/mucki-agent/policies
sudo chmod 0600 /etc/mucki-agent/config.yaml /etc/mucki-agent/secret
sudo chmod 0644 /etc/mucki-agent/policy.yaml
sudo find /etc/mucki-agent/policies -maxdepth 1 -type f \
  \( -name '*.yaml' -o -name '*.yml' \) -exec chmod 0644 {} +
sudo chown root:root /var/lib/mucki-agent && sudo chmod 0755 /var/lib/mucki-agent
sudo chown -R root:root /var/lib/mucki-agent/state
sudo find /var/lib/mucki-agent/state -type d -exec chmod 0700 {} +

sudo mucki-agent config validate --config /etc/mucki-agent/config.yaml
sudo systemctl restart mucki-agent
```

Alternatively rerun `sudo ./install.sh` from the agent package: it resets
all directories, the binary, the unit and the drop-in. It does **not**
touch an existing `config.yaml` and never creates or fixes the `secret`, so
the `chmod 0600` for both is still needed.

If a hard link is reported (`link count is not 1`), find and remove the
second name; `chmod` does not help:

```bash
sudo find / -xdev -samefile /etc/mucki-agent/config.yaml
```

> **Wrong permissions on `/etc` itself.** If `/etc` was changed recursively
> by mistake (for example `chmod -R` or `chown -R`), the agent is only one
> of the victims. Check at least `/etc/shadow` (`0640 root:shadow`),
> `/etc/sudoers` and `/etc/sudoers.d/*` (`0440 root:root`) and
> `/etc/ssh/ssh_host_*_key` (`0600 root:root`) before logging out of the
> current root session.

### Applying a changed policy

| You changed … | Do this |
|---|---|
| only aliases that do not add writable locations (checks, commands, containers, endpoints, services, principals) | `sudo systemctl reload mucki-agent` |
| a `paths` entry or a `destinations` entry (adds or moves a location the agent writes to) | `sudo ./install.sh` from the agent package |

Background: the agent runs in a systemd sandbox in which the whole file system
is read-only, except its state directory and exactly the paths derived from
the policy (all path roots, because `filesystem.acl.read` writes ACLs there,
and all destination directories). `install.sh` regenerates that list as a
systemd drop-in. If you skip it, steps fail with `read-only file system`.

To see which paths the sandbox makes writable:

```bash
sudo mucki-agent policy writable-paths --config /etc/mucki-agent/config.yaml
```

To validate configuration, secret and policy before reloading:

```bash
sudo mucki-agent config validate --config /etc/mucki-agent/config.yaml
```

A reload with an invalid policy keeps the previous one; a running job always
finishes with the policy it started with.

> **Validation does not check cross references.** `config validate` checks
> syntax, field names and limits of every entry. Whether an alias that an
> action or another entry refers to actually exists is only checked when a
> step uses it. Section 7 has a checklist.

---

## 3. The policy file

```yaml
version: 1          # required, must be the integer 1
services:     {}    # systemd units          → service.control
endpoints:    {}    # HTTP(S) probes          → service.wait-http
containers:   {}    # Docker containers       → used by commands
commands:     {}    # fixed argv in a container → docker.container.exec, file.write-pipeline
paths:        {}    # directory roots         → acl.read, checks, destinations
principals:   {}    # backup user (UID/GID)   → acl.read, checks
checks:       {}    # readability rules       → filesystem.assert-readable
destinations: {}    # where dumps are written → file.write-pipeline, file.retention, checks
```

General rules:

* Exactly one YAML document, at most 1 MiB.
* Only the sections above are allowed; every section is optional.
* **Unknown keys are errors**, both sections and fields. A typo never silently
  turns off a safety rule.
* **Alias names**: lowercase letters and digits in groups separated by single
  hyphens, starting with a letter, at most 64 characters
  (`^[a-z][a-z0-9]*(-[a-z0-9]+)*$`). `immich-db-dumps` is valid;
  `Immich_DB`, `db--dumps` and `2fa-data` are not.
* Aliases are unique per section. The same name may appear in different
  sections (e.g. a path and a destination both called `nextcloud-data`), but
  separate names are easier to read.
* Timeouts are whole seconds from 1 to 1800.

### 3.0 Splitting the policy into several files

Instead of one long `policy.yaml`, every project can get its own file in the
policy directory, for example:

```
/etc/mucki-agent/policy.yaml               # shared entries (principals, …) or just `version: 1`
/etc/mucki-agent/policies/immich.yaml      # paths, containers, commands, … of Immich
/etc/mucki-agent/policies/nextcloud.yaml   # everything Nextcloud needs
```

Rules:

* The agent reads `policy.yaml` and then every `*.yaml` and `*.yml` file of
  the directory in lexical order and merges them into one policy.
* **Every file is a complete policy** with `version: 1` and the rules above
  (one document, at most 1 MiB, only known sections and fields).
* The **same section may appear in several files**; its aliases are merged.
* An **alias may be defined only once across all files** (per section). A
  second definition is an error naming both files; nothing overrides
  anything.
* Aliases may refer to aliases of other files (e.g. a destination in
  `nextcloud.yaml` uses the principal `muckisafe-backup` from `policy.yaml`).
* Files starting with `.` and files with other extensions (`.bak`, `.md`,
  `.disabled`, …) are ignored. To switch off a project, rename its file to
  e.g. `nextcloud.yaml.disabled` and reload. A symlink or a subdirectory
  named `*.yaml` is an error.
* At most 256 files. A missing directory counts as empty.
* If **any** file is invalid, the whole policy is rejected: the agent does
  not start, and a reload keeps the previous policy.

### 3.1 `paths`: directory roots

A path alias is an absolute directory the agent may work in. Everything the
agent does below it is opened descriptor-relatively: **symlinks are never
followed** and nothing can escape the root.

```yaml
paths:
  nextcloud-data:
    root: /srv/nextcloud/data   # absolute, clean (no trailing /, no ..), not "/"
    recursive: true             # default false
    maxDepth: 32                # default 32, 1–256
    maxEntries: 2000000         # default 100000, 1–10000000
```

| Field | Meaning |
|---|---|
| `root` | Absolute host path. Must exist when a step uses it. |
| `recursive` | `filesystem.acl.read` on this alias also grants read access to everything below the root. Without it, only the root itself is changed. |
| `maxDepth` | Directory depth limit for recursive walks. Deeper trees fail. |
| `maxEntries` | Entry limit for recursive walks (ACL granting and recursive checks). Exceeding it fails with `more than N entries`. |

**Sizing `maxEntries`.** The default of 100 000 is small for photo libraries,
document archives or Nextcloud data. Count before you set it, and leave room
for growth:

```bash
sudo find /srv/nextcloud/data | wc -l
```

**Writability.** Every path root becomes writable for the agent (it may
write ACLs there). Choose roots no wider than needed.

### 3.2 `principals`: the backup user

The identity that must be able to read the backup sources, normally the user
MuckiSafe's container runs as (`www-data`, UID/GID 33).

```yaml
principals:
  muckisafe-backup:
    uid: 33
    gid: 33
```

UID and GID must be unprivileged (not 0). Usually one principal is enough for
all services.

### 3.3 `containers`: Docker containers

```yaml
containers:
  nextcloud-db:
    name: nextcloud-db-1        # exact name from `docker ps --format '{{.Names}}'`
```

`name` must be the exact container name, not an ID and nothing that Docker
could mistake for an ID prefix (a pure hex string is rejected). Compose
names containers `<project>-<service>-<n>` unless `container_name:` is set:
check with `docker ps`.

A container may additionally be released for `docker.container.control`
(stop, start, restart; section 4.5) with a `control` block:

```yaml
containers:
  nextcloud-app:
    name: nextcloud-app-1
    control:
      stopTimeoutSeconds: 60    # 1–1800, passed to `docker container stop -t`
      startTimeoutSeconds: 120  # 1–1800, covers the start and waitHealthy
      waitHealthy: true         # optional, default false
```

* Without `control` the agent refuses to stop or start the container
  (`policy_rejected`). A container that is only used for commands cannot be
  stopped by an action.
* `stopTimeoutSeconds` is the grace period Docker gives the container before
  it kills it; the agent waits 15 seconds longer for `docker` to return.
* `waitHealthy: true` makes a start wait until Docker reports the container
  `healthy`. The image must define a `HEALTHCHECK`; otherwise the step fails
  instead of silently skipping the check. For an HTTP check of the service,
  use `service.wait-http` after the start instead.
* Unknown keys inside `control` are rejected. An agent older than 0.7.0
  rejects the whole block, so update the agent before the policy.

### 3.4 `commands`: fixed command lines in a container

```yaml
commands:
  nextcloud-mariadb-dump:
    containerAlias: nextcloud-db
    argv:
      - mariadb-dump
      - --defaults-extra-file=/etc/mysql/backup.cnf
      - --single-transaction
      - --quick
      - --databases
      - nextcloud
    timeoutSeconds: 1200
```

The agent runs `docker exec <container> <argv…>` with no TTY, no stdin and a
fixed environment. Rules:

* `argv` has 1–64 items; the first is the program and must not start with `-`.
* **No shells or interpreters as the program**: `sh`, `bash`, `dash`, `zsh`,
  `ash`, `ksh`, `csh`, `tcsh`, `fish`, `busybox`, `env`, `sudo`, `su`, `doas`,
  `xargs`, `python`, `python3`, `perl`, `ruby`, `node`, `php` are rejected.
  Pipes, redirections, `$VAR` or `*` are passed literally, because no shell is
  involved.
* The command runs as the container's default user (usually root inside the
  container). V1 has no option to choose another container user.
* **Never put passwords in `argv`.** They would be visible in the process
  list. Use authentication that the container already has, for example a
  socket login, or an options file mounted read-only into the container
  (`--defaults-extra-file=…` for MariaDB/MySQL, a `.pgpass` for PostgreSQL),
  see section 6.

A command is used in two ways:

* by `docker.container.exec` as a step with an effect inside the container
  (e.g. Bitwarden's `/backup-db.sh` writes its own `.BAK` file), where only
  the exit code matters;
* by `file.write-pipeline` as a **source** whose standard output becomes a
  dump file on the host.

### 3.5 `destinations`: where dumps are written

A destination describes where `file.write-pipeline` publishes its output and
which files `file.retention` may later delete.

```yaml
destinations:
  nextcloud-db-dumps:
    pathAlias: nextcloud-dumps        # a paths alias (the root)
    directory: "."                    # relative to that root; "." = the root itself
    prefix: nextcloud-db-dump-        # file name = prefix + job id + suffix
    suffix: .sql.gz                   # must end in .gz
    owner: 33                         # numeric uid of the written file
    group: 33                         # numeric gid
    mode: "0640"                      # four-digit octal string, at most 0644
    maximumBytes: 21474836480         # size limit of one compressed file (≤ 1 TiB)
    maximumKeep: 10                   # upper bound for "keep" in file.retention (1–10000)
```

* `directory` must already exist on the host. The agent never creates
  directories.
* The file name is always `prefix + <job id> + suffix`, e.g.
  `nextcloud-db-dump-0193f1…c2.sql.gz`. Names never collide and an existing
  file is never replaced.
* Each written file is recorded in a root-protected **manifest** named after
  the destination alias. Retention only ever considers files in this
  manifest; your own or the service's automatic backups in the same directory
  are never touched.
* Writing is atomic: a hidden temporary file is written, fsynced, recorded and
  renamed. A failed or oversized dump leaves no published file.

**The destination's `pathAlias` matters twice:** it decides where the file
goes, and every `file.retention` step for this destination must name the
**same** `pathAlias` (section 4.8).

### 3.6 `checks`: readability rules

A check proves that the backup user can actually read what the backup needs.
The agent evaluates it with the principal's file system identity, so a
successful check means MuckiSafe will not hit `permission denied`.

There are two kinds of check: a path check and a destination check.

**Path check** (exactly one of `pathAlias`/`destinationAlias`):

```yaml
checks:
  nextcloud-data-readable:
    pathAlias: nextcloud-data
    readableBy: muckisafe-backup
    recursive: true                # walk the whole tree (bounded by maxDepth/maxEntries)
  nextcloud-config-readable:
    pathAlias: nextcloud-config
    readableBy: muckisafe-backup
    relativePaths:                 # these files/dirs must be readable (dirs: listable + searchable)
      - config.php
  bitwarden-current-full-backup:
    pathAlias: bitwarden-data
    readableBy: muckisafe-backup
    match:                         # at least N matching regular files in one directory
      directory: bwdata/mssql/backups
      suffix: .BAK
      minimumCount: 1              # default 1
      minimumSize: 1               # bytes
      createdByCurrentRun: true    # only files created since this job started
```

A path check needs at least one of `recursive`, `relativePaths` (≤ 64
entries) or `match`; they can be combined. Relative paths must not be
absolute, must not contain `..`, `.` segments or backslashes; `.` alone means
the root.

**Destination check**: the dump this job wrote must exist, be unchanged and
readable:

```yaml
checks:
  nextcloud-current-run-output:
    destinationAlias: nextcloud-db-dumps
    readableBy: muckisafe-backup
    minimumSize: 1
```

It finds the file through the manifest (by job id), not by name pattern, so
an old dump can never satisfy it.

**Reading with a capability** (`readCapability`, optional, both kinds of
check): when MuckiSafe reads with the capability `CAP_DAC_READ_SEARCH`
instead of ACLs (read mode `capability`), the check must prove exactly that
access:

```yaml
checks:
  nextcloud-data-readable:
    pathAlias: nextcloud-data
    readableBy: muckisafe-backup
    readCapability: dacReadSearch  # the only allowed value
    recursive: true
```

The agent then checks as the principal **plus** `CAP_DAC_READ_SEARCH` and no
other capability: every file is readable and every directory listable and
searchable, regardless of owner, mode and ACLs. Only the checking thread
holds the capability, and the agent discards that thread afterwards. Without
the key the check uses the principal's plain permissions, so a private tree
(`0700`/`0600`, owned by root) fails with `permission denied`. Any other
value is a policy error. If the agent itself does not hold
`CAP_DAC_READ_SEARCH` (systemd `CapabilityBoundingSet`), the check fails
instead of checking without it.

### 3.7 `services`: systemd units

Only for services that run natively under systemd (not in Docker).

```yaml
services:
  jellyfin:
    unit: jellyfin.service               # exact unit name ending in .service
    stopTimeoutSeconds: 30
    startTimeoutSeconds: 120
    requireEmptyCgroupAfterStop: true    # stop only succeeds when no process is left
```

`requireEmptyCgroupAfterStop` makes a `stop` fail unless the unit is inactive
**and** its cgroup has no remaining processes, which guarantees, for example,
that an SQLite database is closed before the backup reads it.

### 3.8 `endpoints`: HTTP(S) health probes

```yaml
endpoints:
  nextcloud-status:
    url: https://cloud.example.org/status.php
    expectedStatuses: [200]
    allowedIpRanges: [203.0.113.10/32]    # where the host name may resolve to
    timeoutSeconds: 120                    # give up after this long
    intervalSeconds: 2                     # retry interval (1–60, ≤ timeout)
    maximumBodyBytes: 65536                # default 65536, max 1048576
    jsonFields:                            # optional: top-level JSON members of a 2xx body
      installed: true
      maintenance: false
    locations:                             # optional: allowed exact redirect per status
      302: /login
```

* `url`: `http` or `https`, no user/password, no `#fragment`. HTTPS
  certificates are verified against the system CAs; there is no option to
  skip verification.
* `allowedIpRanges` (required): the host name is resolved and the agent
  connects **only** if the address lies in one of these canonical CIDR ranges
  (`127.0.0.0/8`, `192.168.1.20/32`, `2001:db8::/64`). This pins the probe to
  your server. For a public domain served by the same host, enter the
  host's public IP as `/32`; for a local port, use `127.0.0.0/8`.
* `expectedStatuses`: the statuses that count as ready (1–16). An action
  may only ask for a subset of these.
* **Redirects are never followed.** A response with a `Location` header fails
  unless `locations` pins exactly that same-origin path for that status. This
  is how Paperless' login redirect is accepted: `302: /accounts/login/?next=/`.
* `jsonFields`: on a 2xx response the body must be a JSON object whose named
  top-level members equal the given string, integer or boolean.
* Until `timeoutSeconds` expires, the probe repeats every `intervalSeconds` as
  long as the service is not ready yet (connection refused, other status,
  field mismatch).

---

## 4. The action (DSL v1)

An action is a JSON object with exactly two members:

```json
{
  "version": 1,
  "steps": [ { "primitive": "…", "…": "…" } ]
}
```

* `version` is the integer `1`.
* `steps` holds 1–64 steps, executed in order. **The first failing step stops
  the action.** If it was the first step, the result code is that step's code
  (e.g. `pipeline_failed`); if earlier steps already ran, the result is
  `partial_failure` with the step's code in brackets:
  `partial_failure – [policy_rejected] step 2 (file.retention) failed: …`.
* Unknown fields, floating-point numbers (`10.0`) and any value not listed
  below are rejected. The administration validates on save and stores the
  canonical form together with its SHA-256; the agent re-validates.
* Field order inside a step does not matter.
* V1 has no parameters. Everything variable lives in the policy.

### 4.1 Overview of the nine primitives

| Primitive | Purpose | Step fields | Policy sections used |
|---|---|---|---|
| `service.control` | start/stop/restart a systemd unit | `serviceAlias`, `operation` | services |
| `service.wait-http` | wait until an HTTP endpoint is ready | `endpointAlias`, `expectedStatuses` | endpoints |
| `docker.container.exec` | run a fixed command in a container | `containerAlias`, `commandAlias`, `arguments` | containers, commands |
| `docker.container.control` | stop/start/restart a container | `containerAlias`, `operation` | containers (with `control`) |
| `file.write-pipeline` | write a command's stdout as a gzip dump | `sourceCommandAlias`, `destinationAlias`, `transforms`, `nameFromRunId` | commands, containers, destinations, paths |
| `file.retention` | delete old dumps this agent wrote | `pathAlias`, `manifestAlias`, `keep` | destinations, paths |
| `filesystem.acl.read` | grant the backup user read access | `pathAlias`, `principalAlias`, optional `relativePath`, `widenMode`, `dryRun` | paths, principals |
| `filesystem.acl.revoke` | take back the grants (agent 0.9.0) | `pathAlias`, `principalAlias`, optional `relativePath`, `dryRun` | paths, principals |
| `filesystem.assert-readable` | prove readability | `checkAlias` | checks, paths/destinations, principals |

### 4.2 `service.control`

```json
{ "primitive": "service.control", "serviceAlias": "jellyfin", "operation": "stop" }
```

`operation` is `start`, `stop` or `restart`. The unit must be loaded. After
the command the agent verifies the state (`active` or `inactive`) and, for
`stop` with `requireEmptyCgroupAfterStop`, the empty cgroup. Errors:
`service_stop_failed`, `service_start_failed`.

Whatever a `pre` action stops must be started again by a **`finally`**
action, not by `post`: `post` does not run when the backup fails.

### 4.3 `service.wait-http`

```json
{ "primitive": "service.wait-http", "endpointAlias": "paperless-web", "expectedStatuses": [200, 302] }
```

`expectedStatuses` must be strictly ascending, unique and a subset of the
endpoint's `expectedStatuses` in the policy. Error: `endpoint_failed`.

### 4.4 `docker.container.exec`

```json
{ "primitive": "docker.container.exec", "containerAlias": "bitwarden-mssql",
  "commandAlias": "bitwarden-full-backup", "arguments": {} }
```

`containerAlias` must be the same container the command is bound to in the
policy (a cross-check, so an action cannot run a command in another
container). `arguments` must be the empty object `{}` in V1. A non-zero exit
code or a timeout fails with `command_failed`.

### 4.5 `docker.container.control`

```json
{ "primitive": "docker.container.control", "containerAlias": "nextcloud-app", "operation": "stop" }
```

`operation` is `start`, `stop` or `restart`; the container needs a `control`
block in the policy (section 3.3). Requires agent 0.7.0 or later: the
administration refuses a hook on an agent that does not report the
capability `docker.container.control`.

The agent reads the state with `docker container inspect` before and after
every change and never trusts the exit code alone:

* `stop` runs `docker container stop -t <stopTimeoutSeconds> <name>` if the
  container runs, then requires it to be `exited` (or `created`) — and still
  so two seconds later. A restart policy or an orchestrator that starts the
  container again right away fails the step.
* `start` runs `docker container start <name>` if the container does not run,
  then requires it to be running and, with `waitHealthy`, `healthy` within
  `startTimeoutSeconds`.
* `restart` is a verified stop followed by a verified start.
* An already stopped (or running) container is not touched again, so the
  step can be retried safely.
* A paused container is an error; the agent never unpauses.

Errors: `container_stop_failed`, `container_start_failed` (also when the
container does not exist or Docker is not reachable: the message names the
failed `inspect`).

As with `service.control`, whatever `pre` stops must be started again by a
**`finally`** action. Restart policy `always` restarts a stopped container
when the Docker daemon restarts, even during the backup; prefer
`unless-stopped` or `no` for a container you stop.

### 4.6 `file.write-pipeline`

```json
{ "primitive": "file.write-pipeline", "sourceCommandAlias": "nextcloud-mariadb-dump",
  "destinationAlias": "nextcloud-db-dumps", "transforms": ["gzip"], "nameFromRunId": true }
```

`transforms` is always `["gzip"]` and `nameFromRunId` always `true` in V1.
Fails with `pipeline_failed` if the command exits non-zero, produces no
output, exceeds `maximumBytes`, or the destination directory is missing or not
writable. The error contains the command's stderr, which is the fastest way to
debug credentials or host names.

### 4.7 `filesystem.acl.read`

```json
{ "primitive": "filesystem.acl.read", "pathAlias": "nextcloud-data", "principalAlias": "muckisafe-backup" }
{ "primitive": "filesystem.acl.read", "pathAlias": "bitwarden-data", "principalAlias": "muckisafe-backup",
  "relativePath": "bwdata/env" }
```

Adds a POSIX ACL entry `user:<uid>:r` (plus `x` for directories; regular files
get read only, never `x`) to the root, the optional `relativePath` below it
and, if the path alias is `recursive`, to every directory and regular file
below. Since 0.9.0 it **never changes the visible mode** (the group bits show
the ACL mask): an object whose mode would change is left alone if the backup
user can already read it, and skipped (a directory with its whole subtree)
otherwise. The skipped paths are reported (count and the first 50) and the
following `filesystem.assert-readable` fails on them. Two optional booleans:
`widenMode: true` allows widening the mask as up to 0.8.x (the examples in
`examples/actions/` use it because they check private data); `dryRun: true`
decides the same but writes nothing. In read mode `capability` setups do not
use this step at all (see the README: "Read modes"); new setups should prefer
that mode, `acl.read` is the fallback. An owner who runs `chmod` himself
resets the mask and with it the grant.

* Symlinks and special files are skipped and never followed.
* The ACL of a regular file with more than one hard link is never changed (it
  would change for the file's other names too, possibly outside the root). If
  the backup user can already read the file (e.g. mode `0644`, an existing ACL
  entry or the owning group), it is accepted unchanged; otherwise the step
  fails. Package managers such as `uv` hard-link installed files from their
  cache, so this typically affects Python environments inside a volume.
* The file system must support ACLs (ext4, xfs and btrfs do by default).

Because new files appear between runs (uploads, documents), put this step
**in every run before** the matching readability check. Error:
`verification_failed`.

### 4.7a `filesystem.acl.revoke`

```json
{ "primitive": "filesystem.acl.revoke", "pathAlias": "nextcloud-data", "principalAlias": "muckisafe-backup",
  "dryRun": true }
```

Agent 0.9.0. Takes back the grants of `filesystem.acl.read` with the same
walker and limits: it removes the entry `user:<uid>` of the principal from
every directory and regular file and restores the visible group bits (a
private key is `0600` again). Other named entries stay (the mask is
recomputed). A revoke never widens: group bits = `group::` AND the old mask
(with other entries: the recomputed mask AND the old mask), so a mode narrowed
by hand after the grant stays narrowed. Symlinks, special files, hard-linked files and default ACLs stay
unchanged. `dryRun: true` only reports. The setup wizard offers it as "Take
back read access" with a preview. Details: `docs/action-dsl-v1.md`.

### 4.8 `file.retention`

```json
{ "primitive": "file.retention", "pathAlias": "nextcloud-dumps",
  "manifestAlias": "nextcloud-db-dumps", "keep": 10 }
```

* `manifestAlias` is a **destination alias**.
* `pathAlias` must be exactly the destination's `pathAlias` from the policy.
  This is a deliberate double entry: it makes visible in the action which
  directory is pruned. A mismatch fails with
  `manifest X belongs to path A, not B`.
* `keep` (1–10000) may not exceed the destination's `maximumKeep`.
* Keeps the newest `keep` files of the manifest and deletes older ones. Before
  deleting anything, every recorded file is verified (regular file, same
  device/inode, one link). On any mismatch **nothing** is deleted
  (`retention_rejected`). Files that vanished are simply forgotten.

### 4.9 `filesystem.assert-readable`

```json
{ "primitive": "filesystem.assert-readable", "checkAlias": "nextcloud-data-readable" }
```

Runs one policy check as the check's principal. One step checks one alias;
use several steps for several roots. Error: `verification_failed` (e.g.
`index/meta.json: permission denied`).

### 4.10 Recommended step order

For a typical service:

```
pre:     [stop service]                 service.control stop            (only if needed)
         [stop app container]           docker.container.control stop   (only if needed, after a
                                                                         command in that container)
         [dump database]                file.write-pipeline
         [prune old dumps]              file.retention
         grant read access              filesystem.acl.read      × each root
         prove read access              filesystem.assert-readable × each root
         [prove dump]                   filesystem.assert-readable (destination check)
post:    [health check]                 service.wait-http
finally: [start service]                service.control start
         [start app container]          docker.container.control start
         [wait until ready]             service.wait-http
```

Grant before you check, and dump before you check the dump.

---

## 5. Actions and hooks in the administration

### 5.1 Action

*Settings → Extensions → Mucki Agent → tab Actions → Create action*

| Field | Meaning |
|---|---|
| Label | free text |
| Technical name | unique id (`a-z`, `0-9`, `-`, `_`, starting with a letter); cannot be changed later |
| Active | inactive actions cannot be used by hooks |
| Idempotency class | `safe`: may be retried automatically (up to 3 attempts) after a lost lease. `non_retryable`: never retried; an interruption ends as `unknown`. |
| Default / maximum timeout | seconds, 45–1800; the maximum bounds the phase budget of hooks |
| Definition | the JSON from section 4; *Validate definition* checks it without saving |

Choose the idempotency class by what the action does:

* **`non_retryable`** for anything additive, i.e. anything that creates
  data: dumps (`file.write-pipeline`), `docker.container.exec` producing a
  backup file, retention. Bitwarden, Immich, Paperless and the Nextcloud
  example are `non_retryable`.
* **`safe`** only if running the whole action twice is harmless: stopping or
  starting a service, waiting for an endpoint, granting ACLs, checks
  (Jellyfin `pre` and `finally`).

The required capabilities are derived from the primitives used. A hook can
only target an agent that reports all of them.

### 5.2 Hook

*Settings → Extensions → Mucki Agent → tab Repository hooks → Assign hook*

| Field | Meaning |
|---|---|
| Facility repository | the backup repository this hook belongs to |
| Phase | `pre` (before the backup), `post` (after a successful backup), `finally` (always at the end) |
| Target agent | the host whose policy defines the aliases |
| Action | see above |
| Phase budget | seconds; `pre`/`post` 45–1800 (default 600), `finally` 45–600 (default 180), and at most the action's maximum timeout |
| Fail backup on error | if the action fails, the backup counts as failed; otherwise the error is only logged |
| Active | |

There is one hook per repository and phase. A repository that still has
legacy commands (*pre/post backup command* in the Facility module) cannot get
agent hooks: set those to *No execution* first.

### 5.2a Setting read access before the first backup

This section describes mode `acl`. In mode `capability` the button reads "Check access" and only
verifies readability; nothing is set on the host (see the README, "Read modes").

The Facility folder browser greys out folders `www-data` cannot read, and a hook needs a finished
repository, so the first read rights cannot come from a backup run. The setup therefore offers
**Set read access now**:

1. Create the setup in the wizard and download the policy.
2. Install the policy on the host (`sudo ./install.sh`, or `sudo systemctl reload mucki-agent`).
3. In the setup list (context menu) or wizard step 6, choose **Set read access now**, select the
   agent and wait for the result. This needs the privilege `muwa_agent.executor` and a folder with
   "grant read access". The job runs only `filesystem.acl.read` and `filesystem.assert-readable`
   (action `setup-<short name>-prepare`); it needs no backup run and no repository.
4. In the Facility repository, select the path in the folder browser.
5. Assign the hooks (wizard step 6) and run the first backup.

If it fails: "Is the current policy installed on the host and reloaded?" (policy or alias not
known to the agent: step 2), "Agent not reachable?" (agent down or not reporting; shown only after
the setup's time budget, its default timeout of 600 seconds by default, has elapsed without the
agent picking up the job, so wait for it instead of aborting early), "Agent is busy
right now, please try again later." (the agent has an open job; also refused while a rollback is
active or a prepare job of this setup runs). The action is repeatable, for example after a policy
change.

### 5.3 The Facility side

The agent prepares; the **Facility repository still does the backup**. Make
sure that:

* every directory the backup should contain is a source of the repository,
  **including the dump directory** of your destination;
* MuckiSafe's container can reach those directories (bind mounts in its
  Compose file);
* the principal's UID/GID matches the user MuckiSafe reads as (33).

---

## 6. Worked example: adding Nextcloud

The same procedure fits any service. The example assumes a typical Docker
Compose installation:

```
/srv/nextcloud/html     → /var/www/html          (app, config/config.php)
/srv/nextcloud/data     → /var/www/html/data     (user files)
container nextcloud-app-1, database container nextcloud-db-1 (MariaDB)
reachable at https://cloud.example.org on this host (public IP 203.0.113.10)
```

Adjust every value to your host.

### Step 1: decide what a consistent backup needs

| Need | How |
|---|---|
| consistent database | dump with `--single-transaction` while Nextcloud runs → `file.write-pipeline` |
| user files and config readable as UID 33 | `filesystem.acl.read` + `filesystem.assert-readable` |
| old dumps cleaned up | `file.retention` |
| Nextcloud still healthy afterwards | `service.wait-http` on `status.php` in `post` |

The database **data directory** (e.g. `/srv/nextcloud/db`) is never a backup
source while the database runs. Back up the dump instead.

### Step 2: give the dump command credentials without exposing them

Create an options file on the host and mount it read-only into the database
container:

```bash
sudo install -d -m 0750 /srv/nextcloud/secrets
sudo tee /srv/nextcloud/secrets/backup.cnf >/dev/null <<'EOF'
[client]
user=nextcloud
password=<MYSQL_PASSWORD from the Nextcloud .env>
EOF
sudo chmod 0600 /srv/nextcloud/secrets/backup.cnf
```

```yaml
# docker-compose.yml of Nextcloud, service "db"
    volumes:
      - /srv/nextcloud/secrets/backup.cnf:/etc/mysql/backup.cnf:ro
```

Recreate the container (`docker compose up -d db`) and test the exact argv by
hand. The output must start with an SQL dump header:

```bash
sudo docker exec nextcloud-db-1 mariadb-dump --defaults-extra-file=/etc/mysql/backup.cnf \
  --single-transaction --quick --databases nextcloud | head -5
```

For PostgreSQL use `pg_dump` with the container's own authentication, like
the Immich example (`pg_dump --clean --if-exists --dbname=nextcloud --username=nextcloud`).

### Step 3: create the dump directory

```bash
sudo install -d -o 33 -g 33 -m 0750 /srv/nextcloud/db-dumps
```

### Step 4: extend the policy

Create `/etc/mucki-agent/policies/nextcloud.yaml` (`root:root 0644`) with
the following content (also shipped as `examples/policies/nextcloud.yaml`). Alternatively merge the sections into
`/etc/mucki-agent/policy.yaml`, where each section may appear only once per
file.

```yaml
version: 1

containers:
  nextcloud-db:
    name: nextcloud-db-1

commands:
  # Online-consistent dump to stdout; the agent compresses it.
  # Credentials come from the read-only mounted options file, never from argv.
  nextcloud-mariadb-dump:
    containerAlias: nextcloud-db
    argv:
      - mariadb-dump
      - --defaults-extra-file=/etc/mysql/backup.cnf
      - --single-transaction
      - --quick
      - --routines
      - --triggers
      - --events
      - --default-character-set=utf8mb4
      - --databases
      - nextcloud
    timeoutSeconds: 1200

paths:
  nextcloud-dumps:
    root: /srv/nextcloud/db-dumps
    recursive: false
  nextcloud-data:
    root: /srv/nextcloud/data
    recursive: true
    maxEntries: 3000000          # after counting with find | wc -l
  nextcloud-config:
    root: /srv/nextcloud/html/config
    recursive: true

destinations:
  nextcloud-db-dumps:
    pathAlias: nextcloud-dumps
    directory: "."
    prefix: nextcloud-db-dump-
    suffix: .sql.gz
    owner: 33
    group: 33
    mode: "0640"
    maximumBytes: 21474836480
    maximumKeep: 14

checks:
  nextcloud-data-readable:
    pathAlias: nextcloud-data
    readableBy: muckisafe-backup
    recursive: true
  nextcloud-config-readable:
    pathAlias: nextcloud-config
    readableBy: muckisafe-backup
    relativePaths:
      - config.php
  nextcloud-current-run-output:
    destinationAlias: nextcloud-db-dumps
    readableBy: muckisafe-backup
    minimumSize: 1

endpoints:
  nextcloud-status:
    url: https://cloud.example.org/status.php
    expectedStatuses: [200]
    allowedIpRanges: [203.0.113.10/32]
    timeoutSeconds: 120
    intervalSeconds: 2
    jsonFields:
      installed: true
      maintenance: false
```

(`principals.muckisafe-backup` is assumed to exist already.)

Then validate and apply. `install.sh` is needed because new paths and a
destination were added:

```bash
sudo mucki-agent config validate --config /etc/mucki-agent/config.yaml
sudo ./install.sh
```

### Step 5: create the actions

`nextcloud-pre` (idempotency class `non_retryable`):

```json
{
  "version": 1,
  "steps": [
    { "primitive": "file.write-pipeline", "sourceCommandAlias": "nextcloud-mariadb-dump",
      "destinationAlias": "nextcloud-db-dumps", "transforms": ["gzip"], "nameFromRunId": true },
    { "primitive": "file.retention", "pathAlias": "nextcloud-dumps",
      "manifestAlias": "nextcloud-db-dumps", "keep": 14 },
    { "primitive": "filesystem.acl.read", "pathAlias": "nextcloud-data", "principalAlias": "muckisafe-backup" },
    { "primitive": "filesystem.acl.read", "pathAlias": "nextcloud-config", "principalAlias": "muckisafe-backup" },
    { "primitive": "filesystem.assert-readable", "checkAlias": "nextcloud-data-readable" },
    { "primitive": "filesystem.assert-readable", "checkAlias": "nextcloud-config-readable" },
    { "primitive": "filesystem.assert-readable", "checkAlias": "nextcloud-current-run-output" }
  ]
}
```

`nextcloud-post` (idempotency class `safe`):

```json
{
  "version": 1,
  "steps": [
    { "primitive": "service.wait-http", "endpointAlias": "nextcloud-status", "expectedStatuses": [200] }
  ]
}
```

### Step 6: wire it up

1. In the Facility repository for Nextcloud, add `/srv/nextcloud/data`,
   `/srv/nextcloud/html/config` and `/srv/nextcloud/db-dumps` as sources (as
   seen from MuckiSafe's container) and set legacy pre/post commands to
   *No execution*.
2. Assign hook `pre` → `nextcloud-pre`, *Fail backup on error* on.
3. Assign hook `post` → `nextcloud-post`.
4. Run one backup manually and check the job result in the administration.

### About maintenance mode

The example does not switch Nextcloud into maintenance mode. `occ` is a PHP
script that must run as the owner of `config.php` (`www-data`), while V1 runs
container commands as the container's default user (root), so `occ` refuses.
`--single-transaction` already gives a consistent database snapshot; files
written during the backup may be newer than the dump, which Nextcloud can
reconcile with `occ files:scan`. If you need strict consistency, stop the
app container during the backup instead: give it a `control` block in the
policy, put `docker.container.control` `stop` first into `nextcloud-pre` and
`start` (followed by `service.wait-http`) into a `nextcloud-finally` action;
`examples/actions/nextcloud-app-stop.json` and
`nextcloud-app-stop-finally.json` show both. The database container keeps
running, so the dump still works.

---

## 7. Checklist for a new service

Policy:

- [ ] Every alias an action uses exists in the right section (`sourceCommandAlias` → commands,
      `destinationAlias`/`manifestAlias` → destinations, `checkAlias` → checks, …).
- [ ] Every entry's references exist: `commands.*.containerAlias`, `destinations.*.pathAlias`,
      `checks.*.pathAlias`/`destinationAlias`, `checks.*.readableBy`.
- [ ] `containers.*.name` matches `docker ps` exactly.
- [ ] A container that an action stops has a `control` block; its restart policy is not `always`.
- [ ] The command works when run by hand with `docker exec <name> <argv…>`.
- [ ] Every path root and destination directory exists.
- [ ] `maxEntries` is above the real entry count of recursive paths.
- [ ] No password in `argv`.
- [ ] `config validate` passes, then `install.sh` (paths/destinations changed) or `systemctl reload`.

Action:

- [ ] `file.retention.pathAlias` equals the destination's `pathAlias`.
- [ ] `keep` ≤ `maximumKeep`.
- [ ] `filesystem.acl.read` comes before the corresponding `assert-readable`.
- [ ] `expectedStatuses` is ascending and allowed by the endpoint.
- [ ] Whatever `pre` stops is started in `finally`.
- [ ] Idempotency class: `non_retryable` if the action creates data.

Facility:

- [ ] The dump directory and all data roots are backup sources.
- [ ] Legacy pre/post commands are disabled.

---

## 8. Troubleshooting

Error messages appear in the job result in the administration and in
`journalctl -u mucki-agent`.

| Message (excerpt) | Cause | Fix |
|---|---|---|
| `X "foo" is not defined in the local policy section Y` | alias missing or misspelled | add it to section Y, `systemctl reload` |
| `… refers to "foo", which is not defined …` | a policy entry references a missing alias | fix the referencing entry |
| `section "x", alias "y" is already defined in …` | the same alias in two policy files | rename one of them or remove the duplicate |
| `policy directory: …: writable by group or others` | policy directory has a too open mode | `chmod 0755 /etc/mucki-agent/policies` |
| `pre_hook_failed – Agent pre hook ended with status timed_out` | agent not running (often exit `78` after a permission error) or hook slower than its deadline | `systemctl status mucki-agent`, see section 2 "File permissions in detail" |
| `…: directory /etc: writable by group or others` (or `owned by a foreign user`) | a parent directory on the path is too open | `chown root:root` + `chmod 0755` on that directory |
| `permissions 0644 exceed 0600` | config or secret readable by others | `chmod 0600 /etc/mucki-agent/config.yaml /etc/mucki-agent/secret` |
| `must be owned by the user running the agent` / `must belong to group root` | config, secret or policy not `root:root` | `chown root:root <file>` |
| `link count is not 1` | file has a second hard link | `find / -xdev -samefile <file>`, remove the other name |
| `open … without following symlinks` | file or a directory on its path is a symlink | replace the symlink with the real file/directory |
| `accessible by group or others (use mode 0700)` | state directory too open | `chmod 0700` on `/var/lib/mucki-agent/state` and its subdirectories |
| `destination X: no such file or directory` | destination directory missing | `install -d -o 33 -g 33 -m 0750 <dir>` |
| `create temporary output: read-only file system` | path/destination added without `install.sh` | `sudo ./install.sh` |
| `source command exited with N stderr: …` | dump command failed; stderr shows why | run the argv by hand with `docker exec` |
| `Unknown server host 'x'` (mariadb-dump) | an options file or default sets a wrong host | `--host=localhost` or fix the options file |
| `Access denied … (using password: NO)` | no credentials reached the dump tool | mount an options file, see section 6 step 2 |
| `the source command produced no output` | command printed nothing to stdout | the command must write the dump to stdout |
| `the output exceeds N bytes` | dump larger than `maximumBytes` | raise `maximumBytes` |
| `manifest X belongs to path A, not B` | `file.retention.pathAlias` ≠ destination `pathAlias` | use A in the action |
| `allows keeping at most N files` | `keep` > `maximumKeep` | lower `keep` or raise `maximumKeep` |
| `nothing was deleted: …` | a recorded dump was replaced, hard-linked or is no regular file | inspect the file, remove the stray copy by hand |
| `… : permission denied` in a check | backup user cannot read a file | add/order `filesystem.acl.read` before the check |
| `more than 100000 entries` | tree larger than `maxEntries` | raise `maxEntries` on the path |
| `refused to follow a symlink or leave the alias root` | root or a checked path is a symlink | point the alias at the real directory |
| `refusing to change the ACL of a hard-linked file the principal cannot read` | hard-linked file below a recursive root that the backup user cannot read yet | exclude that tree, make the file readable (e.g. `chmod o+r`) or remove the hard link (`find <root> -xdev -samefile <file>`) |
| `this run recorded no output in X` | destination check without a preceding write-pipeline in the same action | dump first, then check |
| `resolves to …, outside the allowed address ranges` | DNS result not in `allowedIpRanges` | add the host's IP/range |
| `redirects to …; redirects are not followed` | endpoint redirects | probe the final URL or pin it in `locations` |
| `response field "x" is …, expected …` | `jsonFields` mismatch | check the service's JSON response |
| `unit … is not loaded` | wrong unit name | `systemctl status <unit>` |
| `container X has no control block in the local policy` | container not released for `docker.container.control` | add `control` to the container entry |
| `docker container inspect X failed with 1` | container name wrong or Docker not reachable | `docker ps -a --format '{{.Names}}'` |
| `container X (…) is running again after the stop` | restart policy or orchestrator restarted it | `docker update --restart unless-stopped <name>` |
| `container X (…) has no healthcheck, but the local policy requires waitHealthy` | image without `HEALTHCHECK` | remove `waitHealthy` or add a healthcheck in Compose |
| `container X (…) is paused` | container was paused by hand | `docker unpause <name>` |
| `argv must not start a shell or interpreter` | program is on the forbidden list | call the real binary directly |

---

## 9. Limits of V1

* No parameters: one action per concrete setup; variants need separate aliases
  and actions.
* Container commands run as the container's default user; there is no user
  switch and no environment injection.
* `service.control` controls systemd units only; Docker containers are
  stopped and started with `docker.container.control`, one container per
  step (no Compose projects).
* Output transforms are limited to gzip; there is no encryption step
  (MuckiSafe's repository is encrypted).
* Commands must write the dump to stdout to be used by `file.write-pipeline`;
  tools that only write files go through `docker.container.exec` plus a
  `match` check (Bitwarden pattern) and cannot use retention.
