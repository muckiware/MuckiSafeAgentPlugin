# Step by step: back up the host directory `/etc`

This guide walks through setting up a system backup of the host's `/etc`
in the **Mucki Agent > System backup** tab. The full background (Compose
setup, capability, security, restore) lives in the
[MuckiSafe guide](https://github.com/muckiware/MuckiSafe/blob/main/docs/host-system-backup/README.md).

---

## Part 1: Server prerequisites (one-time)

Normally nothing has to be done on the host itself. The MuckiSafe instance
must, however, run with the current `docker-compose.yml`, which ships with:

- **Mount `/` → `/host` (read-only)** in the `app` and `scheduler`
  containers. `/host/etc` is the host's `/etc`.
- **`cap_add: DAC_READ_SEARCH`**: lets restic read root-owned files
  (e.g. `/etc/shadow`, `/etc/ssl/private`).
- **Mount `/var/backups/muckisafe`**: the repositories live here; on the host
  under `BACKUP_REPOS_PATH` (default `./backup-repos`).
- **No** `security_opt: no-new-privileges` on `app`/`scheduler`. It would
  drop the file capability restic relies on.

After changing the Compose file:

```bash
docker compose pull
docker compose up -d     # a "restart" does NOT apply new mounts/capabilities
```

Also required: MuckiSafeAgentPlugin 0.5.0 or later and
`muckiware/facility-plugin` 0.12.0 or later.

**Optional: check read access on the command line.** Always run the checks
as `www-data`; a test as root gives a false green.

```bash
docker compose exec -u www-data scheduler sh -c 'grep CapBnd /proc/self/status; ls /host/etc/os-release'
docker compose exec scheduler getcap /usr/lib/muckisafe/restic-host
#  → /usr/lib/muckisafe/restic-host cap_dac_read_search=ep
```

## Part 2: Permission

Your admin user needs the additional permission **system_backup** of the
Mucki Agent ("Set up, switch and release the system backup"). It bundles the
Facility privileges for creating and changing repositories. An administrator
with full access already has it.

## Part 3: Check the status

1. In the administration open **Settings > Plugins > Mucki Agent** and switch
   to the **System backup** tab.
2. Check the status list in the top card:
   - **Host directories (/host):** must be "mounted". Otherwise the warning
     "/host not mounted" appears and the switch cannot be turned on. Go back
     to Part 1.
   - **Read access (CAP_DAC_READ_SEARCH):** should be "Yes".
   - **no-new-privileges active:** should be "No".
   - **Repository mount present:** should be "Yes". Otherwise the warning
     "Repository directory not mounted" appears.
3. Click **Check read access**. Expected result: the green message
   "Read access available". "Read access missing" means the capability does
   not take effect; check Part 1.

## Part 4: Set up "Backup of /etc"

The card **Backup of /etc** is always present because `/etc` is a fixed set.
You do not enter the host path here.

4. **Choose a mode:**
   - **Create new**: the usual case, creates a new restic repository.
   - **Take over existing restic repository**: a restic repository already
     exists; path and password are required and the password is verified.
   - **Link to Facility repository**: for instances set up with the old
     manual guide. Select the existing Facility repository; no presets are
     written. Continue with step 8.
5. **Repository path**: prefilled with `/var/backups/muckisafe/host-etc`.
   Usually keep it. The folder icon opens a browser for the container's file
   system. `/` and anything at or below `/host` are blocked.
6. **Password** and **Repeat password** (repeat only for "Create new").
   **Store the password safely and separately from the host.** Without it
   the repository cannot be read, not even on the host, and no restore is
   possible.
7. **Restore path**: prefilled with `/var/restores/muckisafe/host-etc`.
   Usually keep it; it must differ from the repository path.
8. Click **Set up**. The button is enabled only once all fields are valid.
   The message "The backup was set up." confirms it. The card then shows the
   host path, a link to the Facility repository and "Last statistics"
   (initially "–").

The plugin writes these presets into the Facility repository:

| Setting | Value for `/etc` |
|---|---|
| Source | `/host/etc` |
| Schedule | daily at 02:30 UTC (`30 2 * * *`) |
| Retention | 7 daily, 4 weekly, 6 monthly, 0 yearly |
| Excludes | none |

## Part 5: Turn the system backup on

9. Turn on the switch **System backup active** at the top. While it is off
   the repository is created but stays inactive; turning the switch on
   activates it. The order of setup and switch therefore does not matter.
10. Turning it off later only pauses: the plugin remembers which backups were
    active and restores exactly that state when switched on again.
    Repositories and snapshots are kept.

## Part 6: First run and verification

11. Open the **Facility repository** via the link in the card and start a
    **manual backup run** instead of waiting for 02:30 UTC.
12. Check the log: **no exit code 3** and **no `permission denied`
    messages**. Exit code 3 means files could not be read and the capability
    does not take effect (Part 1).
13. Fine-tune schedule, retention or additional excludes directly in
    Facility afterwards. The plugin never overwrites those changes.

---

## Restoring

Do **not** restore system files from `/etc` through the administration. The
container restores as `www-data`, so owners and permissions are lost.
Restore on the host as root with restic instead:

```bash
REPO=./backup-repos/host-etc
sudo restic -r "$REPO" snapshots
sudo restic -r "$REPO" restore latest --target /root/restore --include /host/etc/nginx
sudo diff -r /root/restore/host/etc/nginx /etc/nginx
sudo rsync -aHAX --numeric-ids /root/restore/host/etc/nginx/ /etc/nginx/
```

Snapshot paths start with `/host/...`; drop that prefix when copying back.
Never restore a complete `/etc` over a running system; work per service.

## Troubleshooting

| Symptom | Cause / fix |
|---|---|
| Switch greyed out, warning "/host not mounted" | Compose without the `/host` mount, or only `restart` instead of `up -d` |
| "Read access missing" or exit code 3 | `cap_add` missing or `no-new-privileges` set |
| "The repository path must not be located under /host." | Repository or restore path lies in `/host`; keep the suggestion |
| Card shows "Presets incomplete" | The source `/host/etc` was removed in Facility; click "Reapply presets" |
| Card shows "Repository missing" | The Facility repository was deleted; "Release" the backup and set it up again |
