# Host-Systemsicherung Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Jede MuckiSafe-Instanz kann den Host lesen, und das Agent-Plugin bietet eine vorkonfigurierte, schaltbare Systemsicherung (`/etc`, `/var`, weitere Host-Pfade) auf Basis normaler Facility-Repositories.

**Architecture:** Der Container hängt `/` read-only unter `/host` ein, gibt `app`/`scheduler` `DAC_READ_SEARCH` und wählt per Startskript `/usr/bin/restic` die restic-Kopie mit Datei-Capability nur, wenn das Bounding-Set sie erlaubt. Das Agent-Plugin legt über Facility-Services Repositories an (neu/Übernahme/Verknüpfung), merkt sie sich in `muwa_agent_system_backup`, schaltet sie zustandserhaltend und sperrt `/host`-Quellen für alle anderen Facility-Repositories.

**Tech Stack:** Docker/Compose, Bash, Shopware 6.6/6.7, PHP 8.3–8.5, PHPUnit 11, Vue (Shopware-Admin), `muckiware/restic ^1.7`, `muckiware/facility-plugin` 0.12.

**Spec:** `docs/superpowers/specs/2026-12-03-host-system-backup-design.md` (im Agent-Plugin)

## Global Constraints

- **Keine Commit-Schritte.** Der User committet in allen drei Repos selbst. Arbeit auf Feature-Branches, Änderungen uncommitted liegen lassen. Branches: Facility `feat/backup-exclude-patterns` (existiert), Agent-Plugin `feat/host-system-backup`, MuckiSafe `feat/host-system-backup`.
- Host-Mount ist immer read-only. Instanzen ohne `cap_add` dürfen keine Backups verlieren.
- Das Plugin schreibt Vorgaben nur beim Anlegen/Übernehmen. Anpassungen in Facility überschreibt es nie.
- Passwörter nie loggen, nie in Messages, API-Antworten oder Prozess-Argumenten.
- Agent-Plugin: `muckiware/facility-plugin` `>=0.12.0 <1.0`, Version `v0.5.0`; Facility: Version `v0.12.0`, `muckiware/restic ^1.7`.
- Shopware 6.6 **und** 6.7. Admin: `sw-textarea-field` mit `:value` + `:model-value` und beiden Update-Events, kein `:help-text` in `sw-modal`, Platzhalter-Snippets per `$t(key, {...})`.
- Agent-Plugin-Code: `declare(strict_types=1)`, `final` Klassen, Constructor Promotion, `readonly` wo möglich (bestehender Stil des Plugins).
- Tests in sw67 nur per `ddev exec`; vor Läufen `ddev mutagen sync`. Volle Facility-Suite: Agent-Plugin in `db_test` vorher deaktivieren, danach aktivieren.
- Konstanten aus dem Spec, wörtlich:
  - Quellen `/host/etc`, `/host/var`, weitere `/host<pfad>`; Namen `Host /etc`, `Host /var`, `Host <pfad>`
  - Cron `30 2 * * *` (etc), `0 3 * * *` (var), `30 3 * * *` (weitere); Zeitzone `UTC`
  - Aufbewahrung 7/4/6/0 (täglich/wöchentlich/monatlich/jährlich); Typ `noneDatabase`
  - var-Excludes: `/host/var/lib/docker`, `/host/var/lib/containerd`, `/host/var/lib/lxcfs`, `/host/var/lib/snapd/snaps`, `/host/var/snap`, `/host/var/cache`, `/host/var/tmp`, `/host/var/crash`, `/host/var/lib/apt/lists`, `/host/var/lib/mucki-agent/wakeup`, `/host/var/lib/mysql`, `/host/var/lib/postgresql` + aus Mounts abgeleitet, Fallback `/host/var/backups/muckisafe`
  - Pfadvorschläge `/var/backups/muckisafe/host-<name>`, `/var/restores/muckisafe/host-<name>`
  - Recht `muwa_agent.system_backup`; Fehlercode `MUWA_AGENT_HOST_SOURCE_FORBIDDEN`; Config-Key `MuckiSafeAgentPlugin.config.systemBackupEnabled` (Default `false`)

## Review Focus

1. **Host-Pfad mit Umgehungsversuch** (`/host/../host/etc`, `/host//etc`, `/hostfoo`, `/host`): die Sperre muss `/host` und alles darunter abweisen, `/hostfoo` aber erlauben. → Task 7, `testRejectsHostPathVariants` / `testAllowsSimilarPrefix`.
2. **Facility-Repository wurde in Facility gelöscht**, während der Schalter aus ist (gemerkter Zustand vorhanden): Einschalten darf nicht abbrechen, die Sicherung erscheint als „Repository fehlt“. → Task 9, `testEnableSkipsMissingRepository`.
3. **Übernahme scheitert** (falsches Passwort, Pfad schon verwaltet): kein Eintrag in `muwa_agent_system_backup`, Facility-Code kommt beim User an. → Task 8, `testTakeoverFailureStoresNothing`.
4. **Instanz ohne `/host`** (älteres Compose): Status meldet „nicht eingehängt“, Einschalten wird abgewiesen, bestehende Facility-Backups unberührt. → Task 9, `testEnableRejectedWithoutHostMount`; Task 2, Test „ohne cap_add“.
5. **`/host/etc/hostname` fehlt oder enthält Zeilenumbruch/Leerzeichen**: Hostname leer bzw. getrimmt, kein Fehler. → Task 6, `testHostnameIsTrimmedOrEmpty`.

---

## Teil A — Facility

### Task 1: Facility 0.12.0 vorbereiten

**Files:**
- Modify: `MuckiFacilityPlugin/composer.json` (`"version": "v0.12.0"`)
- Modify: `MuckiFacilityPlugin/CHANGELOG.md` (`[Unreleased]` → `[0.12.0]`)
- Modify: `MuckiFacilityPlugin/CLAUDE.md` (Fakten-Tabelle: Version `v0.12.0`)
- Modify: sw67 `composer.lock` (per `composer update`)

**Interfaces:**
- Produces: installierte Facility `v0.12.0` mit `muwa_backup_repository.excludePatterns` (JsonField) und `BackupRepositorySettings::setExcludePatterns(array)`.

- [ ] **Step 1:** Version und Changelog wie oben ändern (Branch `feat/backup-exclude-patterns`).
- [ ] **Step 2:** `ddev composer update muckiware/facility-plugin` → Lock zeigt `v0.12.0`.
- [ ] **Step 3:** `plugin:refresh` und `plugin:update MuckiFacilityPlugin` für `db` und mit `DATABASE_URL=mysql://root:root@db:3306/db_test`.
- [ ] **Step 4:** Unit-Suite: `ddev exec "cd custom/static-plugins/MuckiFacilityPlugin && /var/www/html/vendor/bin/phpunit -c phpunit.unit.xml"` → `OK`.

---

## Teil B — MuckiSafe-Container (`~/shopdev/MuckiSafe`)

### Task 2: restic-Startskript und Capability im Image

**Files:**
- Create: `docker/restic-select.sh` (wird zu `/usr/bin/restic`)
- Modify: `docker/Dockerfile:173-226` (restic-Installation)
- Test: `tests/restic-capability-test.sh`

**Interfaces:**
- Produces: im Image `/usr/lib/muckisafe/restic` (ohne Capability), `/usr/lib/muckisafe/restic-host` (`cap_dac_read_search=ep`), `/usr/bin/restic` (Startskript). Aufrufer sehen dieselbe CLI wie bisher.

- [ ] **Step 1: Failing test schreiben.** `tests/restic-capability-test.sh` (Stil wie `tests/ssh-keys-test.sh`, `set -euo pipefail`, Image per `IMAGE=${IMAGE:-muckisafe:local}`), vier Fälle, jeweils `docker run --rm -u www-data --entrypoint ...`:
  1. ohne `cap_add`: `restic version` → Exit 0 (alte Composes laufen weiter)
  2. ohne `cap_add`, `-v /etc:/host/etc:ro`: Probe-Backup von `/host/etc` in `/tmp/probe` → Exit 3
  3. mit `--cap-add DAC_READ_SEARCH`, gleicher Mount: Probe-Backup → Exit 0
  4. mit `--cap-add DAC_READ_SEARCH --security-opt no-new-privileges`: `restic version` → Exit 0 (startet, auch wenn die Capability verworfen wird)
- [ ] **Step 2:** Test gegen das aktuelle Image laufen lassen → Fall 3 FAIL (Exit 3).
- [ ] **Step 3: Implementieren.**
  - Dockerfile: `libcap2-bin` installieren; heruntergeladenes Binary nach `/usr/lib/muckisafe/restic`; `cp` nach `/usr/lib/muckisafe/restic-host`; `setcap cap_dac_read_search=+ep` darauf; `getcap` im Build ausgeben; `COPY docker/restic-select.sh /usr/bin/restic` mit `0755`; `restic version` als Build-Check bleibt.
  - `restic-select.sh`: liest `CapBnd` aus `/proc/self/status`, prüft Bit 2 (`0x4`), dann `exec /usr/lib/muckisafe/restic-host "$@"`, sonst `exec /usr/lib/muckisafe/restic "$@"`. Keine Ausgabe eigener Texte, keine Env-Variablen als Schalter.
- [ ] **Step 4:** `docker build -f docker/Dockerfile -t muckisafe:local .` und Test → alle vier Fälle PASS.

### Task 3: Compose-Standard, Doku

**Files:**
- Modify: `docker-compose.yml` (Services `app`, `scheduler`)
- Delete: `docker-compose.override.yml`
- Modify: `README.md` (Abschnitte „Backup repositories on the host“, `BACKUP_REPOS_PATH`/`RESTORE_REPOS_PATH`, neuer Abschnitt „Host system backup“)
- Modify: `docs/host-system-backup/README.md` (auf neuen Stand kürzen)
- Modify: `docker-compose.ssh.yml` nur falls es `app`/`scheduler`-Volumes überschreibt (prüfen)
- Test: `tests/compose-config-test.sh`

**Interfaces:**
- Consumes: Image aus Task 2.
- Produces: im Container `/host` (ro), `/var/backups/muckisafe`, `/var/restores/muckisafe` als Mounts; `DAC_READ_SEARCH` im Bounding-Set von `app` und `scheduler`.

- [ ] **Step 1: Failing test schreiben.** `tests/compose-config-test.sh` nutzt `docker compose -f docker-compose.yml config --format json` (Dummy-`.env`-Werte per Env) und prüft mit `jq` für `app` **und** `scheduler`: Volume mit `source == "/"`, `target == "/host"`, `read_only == true`; Volumes mit Ziel `/var/backups/muckisafe` und `/var/restores/muckisafe`; `cap_add` enthält `DAC_READ_SEARCH`; `security_opt` enthält kein `no-new-privileges`.
- [ ] **Step 2:** Test laufen lassen → FAIL.
- [ ] **Step 3: Implementieren.** Long Syntax für `/`→`/host` mit `read_only: true`; `bind: { recursive: readonly }` nur, wenn `docker compose config` es mit der lokal installierten Compose-Version akzeptiert, sonst Kommentar „Docker Engine ≥ 25 empfohlen“. Repo-/Restore-Mounts mit `${BACKUP_REPOS_PATH:-./backup-repos}` / `${RESTORE_REPOS_PATH:-./backup-repos}`. Kommentarblock: was `/host` freigibt, wie man es per eigenem Override abschaltet.
- [ ] **Step 4:** Test → PASS.
- [ ] **Step 5: Doku.** README: Override-Abschnitt ersetzen (Mounts jetzt Standard; ein vorhandenes Override mit gleichen Zielen funktioniert weiter und kann weg). `docs/host-system-backup/README.md`: Voraussetzungen (Compose ≥ diese Version, Docker ≥ 25), Einrichtung im Tab „Mucki Agent → Systemsicherung“, Restore als root auf dem Host (Schritt 6 der alten Anleitung bleibt inhaltlich, Pfade `/host/...`), Abschalten, Sicherheit (inkl. „root im Container liest den Host“), Hinweis für Instanzen mit alter Anleitung (Override entfernen, Repositories im Tab verknüpfen).
- [ ] **Step 6:** `docker compose up -d` mit `muckisafe:local`, dann `docker compose exec -u www-data scheduler sh -c 'grep CapBnd /proc/self/status; ls /host/etc/os-release'` → Bit 2 gesetzt, Datei vorhanden.

---

## Teil C — Agent-Plugin (`custom/static-plugins/MuckiSafeAgentPlugin`)

Testbefehle (aus sw67-Root):
- Unit: `ddev exec "./vendor/bin/phpunit --configuration=custom/static-plugins/MuckiSafeAgentPlugin/phpunit.xml.dist --testsuite Unit"`
- Integration: `ddev exec "./vendor/bin/phpunit --configuration=custom/static-plugins/MuckiSafeAgentPlugin/phpunit.xml.dist --testsuite Integration"`

### Task 4: Abhängigkeit auf Facility 0.12, Version 0.5.0

**Files:**
- Modify: `composer.json` (`"version": "v0.5.0"`, `"muckiware/facility-plugin": ">=0.12.0 <1.0"`)
- Modify: Tests, die `0.11.3` erwarten (per `grep -rn "0.11.3" tests src README.md`)
- Modify: `README.md` (Requirements, Facility-Tabelle)

**Interfaces:**
- Produces: `FacilityVersionRequirement::constraint()` liefert `>=0.12.0 <1.0`.

- [ ] **Step 1:** Erwartungen in den betroffenen Tests auf `0.12.0` ändern → Unit-Suite FAIL.
- [ ] **Step 2:** `composer.json` ändern.
- [ ] **Step 3:** sw67: Root-Constraint `muckiware/mucki-safe-agent-plugin` auf `^0.5`, `ddev composer update muckiware/mucki-safe-agent-plugin muckiware/facility-plugin`, `plugin:refresh`, `plugin:update MuckiSafeAgentPlugin` für `db` und `db_test`, `APP_ENV=test bin/console cache:clear`.
- [ ] **Step 4:** Unit-Suite → PASS.

### Task 5: Tabelle `muwa_agent_system_backup`

**Files:**
- Create: `src/Migration/Migration<timestamp>CreateSystemBackup.php` (`public const TABLE_NAME = 'muwa_agent_system_backup'`)
- Create: `src/Core/Content/SystemBackup/SystemBackupDefinition.php`, `SystemBackupEntity.php`, `SystemBackupCollection.php`
- Modify: `src/Resources/config/services.xml` (Definition mit `shopware.entity.definition`)
- Modify: `src/MuckiSafeAgentPlugin.php` (Uninstall-Drop-Liste)
- Modify: `src/Subscriber/AgentEntityWriteGuardSubscriber.php` (`GUARDED_ENTITIES` + `SystemBackupDefinition::ENTITY_NAME`)
- Test: `tests/Integration/Migration/SystemBackupMigrationTest.php`, Ergänzung `tests/Integration/Plugin/UninstallTest.php`, `tests/Unit/Subscriber/AgentSubscriberTest.php`

**Interfaces:**
- Produces: Entity `muwa_agent_system_backup` mit Feldern `id`, `setKey` (string `etc|var|custom`), `hostPath` (string, unique), `backupRepositoryId` (?string, FK `muwa_backup_repository`, `ON DELETE SET NULL`), `provisioned` (bool), `savedActive` (?bool), `savedScheduleEnabled` (?bool), `createdAt`, `updatedAt`. Alle Felder `WriteProtected(Context::SYSTEM_SCOPE)`. Konstanten `SystemBackupDefinition::SET_ETC = 'etc'`, `SET_VAR = 'var'`, `SET_CUSTOM = 'custom'`.

- [ ] **Step 1: Failing tests.** `testTableAndColumnsExist` (alle Spalten, Unique-Index auf `host_path`); `testRepositoryDeleteNullsReference` (Facility-Repository löschen → `backup_repository_id` NULL); Uninstall-Test erwartet Drop der Tabelle; Guard-Test: Admin-API-Write auf `muwa_agent_system_backup` wird abgewiesen.
- [ ] **Step 2:** Tests → FAIL.
- [ ] **Step 3:** Migration (Spalten-Check per `columnExists`/`CREATE TABLE IF NOT EXISTS`), DAL-Klassen, Registrierung, Drop-Liste, Guard-Liste.
- [ ] **Step 4:** Migration in `db`/`db_test` ausführen (`database:migrate MuckiSafeAgentPlugin --all`), Tests → PASS.

### Task 6: Vorgaben, Host-Pfade, Host-Umgebung

**Files:**
- Create: `src/Service/SystemBackup/HostPath.php`
- Create: `src/Service/SystemBackup/SystemBackupDefaults.php`
- Create: `src/Service/SystemBackup/HostEnvironment.php`
- Test: `tests/Unit/Service/SystemBackup/HostPathTest.php`, `SystemBackupDefaultsTest.php`, `HostEnvironmentTest.php`

**Interfaces:**
- Produces:
  - `HostPath::normalize(string $path): string` — absolut, `//` zusammengefasst, `.`/`..` aufgelöst, ohne abschließendes `/`; wirft `\InvalidArgumentException` bei relativem Pfad, `/`, Steuerzeichen.
  - `HostPath::isUnderHost(string $path): bool` — `true` für `/host` und alles darunter (nach `normalize`), `false` für `/hostfoo`.
  - `HostPath::toSource(string $hostPath): string` — `/etc` → `/host/etc`.
  - `SystemBackupDefaults` (final, readonly), `__construct(HostEnvironment $environment)`, `forSet(string $setKey, string $hostPath): SystemBackupPreset`.
  - `SystemBackupPreset` (final readonly DTO im selben Ordner): `name`, `source`, `excludePatterns` (list<string>), `cronExpression`, `timezone`, `forgetDaily`, `forgetWeekly`, `forgetMonthly`, `forgetYearly`, `hostname`, `backupType`.
  - `HostEnvironment::__construct(string $hostRoot = '/host', string $procRoot = '/proc')`; `isHostMounted(): bool` (`<hostRoot>/etc/os-release` lesbar); `hostname(): string`; `hasReadCapabilityInBoundingSet(): bool` (`CapBnd` Bit 2 aus `<procRoot>/self/status`); `hasNoNewPrivileges(): bool`; `mountSourceUnder(string $containerPath): ?string` (Feld *root* aus `<procRoot>/self/mountinfo` für den Mountpoint `$containerPath`, `null` wenn kein eigener Mount); `isMountPoint(string $containerPath): bool`.

- [ ] **Step 1: Failing tests** (Fake-Roots in `sys_get_temp_dir()`):
  - `HostPathTest`: `testRejectsHostPathVariants` (`/host`, `/host/`, `/host//etc`, `/host/../host/etc`, `/x/../host/etc` → `isUnderHost` true), `testAllowsSimilarPrefix` (`/hostfoo`, `/var/host` → false), `testNormalizeRejectsRootAndRelative`, `testToSource` (`/opt/foo` → `/host/opt/foo`).
  - `SystemBackupDefaultsTest`: `testEtcPreset` (Name `Host /etc`, Quelle `/host/etc`, Excludes `[]`, Cron `30 2 * * *`, `UTC`, 7/4/6/0, Typ `noneDatabase`); `testVarPresetExcludes` (die zwölf festen Muster in Spec-Reihenfolge + `/host/var/backups/muckisafe` als Fallback, wenn `mountSourceUnder` null liefert); `testVarPresetDerivesRepositoryMountExclude` (mountinfo-Root `/var/opt/muckisafe/backup-repos` für `/var/backups/muckisafe` → Exclude `/host/var/opt/muckisafe/backup-repos` statt Fallback; Root außerhalb `/var` → kein Zusatz-Exclude); `testCustomPreset` (`/opt/foo` → `Host /opt/foo`, `/host/opt/foo`, Cron `30 3 * * *`, Excludes `[]`).
  - `HostEnvironmentTest`: `testHostnameIsTrimmedOrEmpty` (`"srv01\n"` → `srv01`; fehlende Datei → `''`; Inhalt mit innerem Zeilenumbruch → nur erste Zeile), `testCapabilityBit` (`CapBnd: 00000000a80425fb` → false, `...a80425ff` → true), `testMountSourceUnder`.
- [ ] **Step 2:** Tests → FAIL.
- [ ] **Step 3:** Implementieren; Services in `services.xml` (`HostEnvironment` ohne Argumente = Produktionspfade).
- [ ] **Step 4:** Tests → PASS.

### Task 7: Host-Quellen-Sperre

**Files:**
- Create: `src/Subscriber/SystemBackupHostSourceGuardSubscriber.php`
- Create: `src/Service/SystemBackup/SystemBackupWriteContext.php`
- Modify: `src/Resources/config/services.xml`
- Test: `tests/Unit/Subscriber/SystemBackupHostSourceGuardSubscriberTest.php`, `tests/Integration/Subscriber/SystemBackupHostSourceGuardHttpTest.php`

**Interfaces:**
- Consumes: `HostPath::isUnderHost()` (Task 6), Entity aus Task 5.
- Produces:
  - `SystemBackupWriteContext::mark(Context $context): void` / `isMarked(Context $context): bool` — Context-State-Flag `muwa_agent.system_backup.provisioning` (per `Context::addState`/`hasState`).
  - Subscriber auf `PreWriteValidationEvent`: für jeden Insert/Update-Command von `muwa_backup_repository` mit Payload-Key `backup_paths`: dekodiert das JSON, prüft jedes `backupPath` mit `isUnderHost`; erlaubt, wenn `isMarked($context)` oder die Repository-ID in `muwa_agent_system_backup.backup_repository_id` steht (eine DBAL-Abfrage pro Event). Verstoß → `WriteConstraintViolationException` mit Meldung `MUWA_AGENT_HOST_SOURCE_FORBIDDEN: Backup paths below /host are reserved for the system backup of MuckiSafe Agent.` Gilt in jedem Scope (auch System).

- [ ] **Step 1: Failing tests.** Unit: `testRejectsHostSourceForUnlinkedRepository`, `testAllowsHostSourceForLinkedRepository`, `testAllowsMarkedContext`, `testIgnoresOtherPaths` (`/var/www/html/files`), `testAppliesInSystemScope`. HTTP: Admin-API `PATCH /api/muwa-backup-repository/{id}` mit `backupPaths` `[{backupPath: '/host/etc', ...}]` → 400 mit Code im Detail.
- [ ] **Step 2:** Tests → FAIL.
- [ ] **Step 3:** Implementieren.
- [ ] **Step 4:** Tests → PASS; zusätzlich Facility-Unit-Suite → OK (Sperre darf normale Pfade nicht stören).

### Task 8: Provisioner (neu, Übernahme, Verknüpfen, Vorgaben erneut anwenden, Lösen)

**Files:**
- Create: `src/Service/SystemBackup/SystemBackupProvisioner.php`
- Create: `src/Service/SystemBackup/SystemBackupSetupRequest.php` (final readonly DTO)
- Create: `src/Exception/SystemBackupException.php` (mit `getErrorCode(): string`)
- Modify: `src/Resources/config/services.xml` (Facility-Services per ID: `MuckiFacilityPlugin\Services\Content\BackupRepository`, `MuckiFacilityPlugin\Services\RepositoryTakeover`, `MuckiFacilityPlugin\Schedule\ScheduleConfiguration`, `muwa_backup_repository.repository`, `muwa_agent_system_backup.repository`)
- Test: `tests/Unit/Service/SystemBackup/SystemBackupProvisionerTest.php`

**Interfaces:**
- Consumes: Tasks 5–7; Facility `BackupRepository::initRepository(BackupRepositorySettings)`, `BackupRepository::prepareStoredPassword(string, PasswordSource)`, `BackupRepository::createBackupRepository(BackupRepositorySettings, string, PasswordSource)`, `RepositoryTakeover::takeover(string $id, string $path, string $password, string $restorePath): int`, `ScheduleConfiguration::configure(string $repositoryId, bool $enabled, string $cron, string $timezone)`.
- Produces:
  - `SystemBackupSetupRequest(string $mode /* new|takeover|link */, string $setKey, string $hostPath, ?string $repositoryPath, #[\SensitiveParameter] ?string $password, ?string $passwordRepeat, ?string $restorePath, ?string $linkRepositoryId)`.
  - `SystemBackupProvisioner::setup(SystemBackupSetupRequest $request, bool $systemBackupEnabled): string` (gibt die `muwa_agent_system_backup`-ID zurück).
  - `SystemBackupProvisioner::reapplyDefaults(string $systemBackupId, bool $systemBackupEnabled): void` (nur für `provisioned = true`).
  - `SystemBackupProvisioner::release(string $systemBackupId): void` (löscht nur den Eintrag).
  - Fehlercodes in `SystemBackupException`: `MUWA_AGENT_SYSTEM_BACKUP_INVALID_INPUT`, `..._DUPLICATE_HOST_PATH`, `..._REPOSITORY_UNDER_HOST`, `..._PASSWORD_MISMATCH`, `..._LINK_NOT_FOUND`; Facility-Takeover-Fehler werden mit ihrem `MUWA_TAKEOVER_*`-Code durchgereicht.

Ablauf `setup` (Reihenfolge ist Teil des Vertrags): validieren (Task-6-Regeln; Repository-/Restore-Pfad nicht `isUnderHost`; Passwortwiederholung bei `new`; `hostPath` eindeutig) → bei `new` `initRepository` + `createBackupRepository` (Passwortquelle `PasswordSource::ENCRYPTED`, neue ID `Uuid::randomHex()`), bei `takeover` `takeover(...)`, bei `link` Existenz prüfen → bei `new`/`takeover` Vorgaben per DAL-Update im System-Scope mit `SystemBackupWriteContext::mark` (Name, `backupPaths` = `[['id' => <uuid>, 'isDefault' => false, 'backupPath' => <source>, 'compress' => true, 'position' => 0]]`, `excludePatterns`, `forgetDaily/Weekly/Monthly/Yearly`, `hostname`, `type`, `active` = `$systemBackupEnabled`) und `configure(id, $systemBackupEnabled, preset.cron, preset.timezone)` → Eintrag schreiben (`provisioned` = Modus ≠ `link`). Schlägt ein Schritt nach dem Facility-Anlegen fehl, Eintrag trotzdem schreiben und Exception werfen (Tab zeigt „unvollständig“; `reapplyDefaults` behebt es).

- [ ] **Step 1: Failing tests** (Facility-Services und Repositories gemockt):
  - `testNewCreatesRepositoryAppliesDefaultsAndLinks` (Reihenfolge der Aufrufe, Update-Payload enthält die Spec-Werte, `configure` mit `30 2 * * *`, `UTC`, Eintrag `provisioned = true`)
  - `testTakeoverAppliesDefaults` (Takeover statt Init)
  - `testLinkWritesNoDefaults` (kein DAL-Update am Repository, kein `configure`, `provisioned = false`)
  - `testTakeoverFailureStoresNothing` (Takeover wirft → kein Eintrag, Code durchgereicht)
  - `testRejectsRepositoryPathUnderHost`, `testRejectsDuplicateHostPath`, `testRejectsPasswordMismatch`
  - `testPasswordNeverInExceptionMessage`
  - `testReapplyDefaultsOnlyForProvisioned`
  - `testReleaseKeepsFacilityRepository`
- [ ] **Step 2:** Tests → FAIL.
- [ ] **Step 3:** Implementieren.
- [ ] **Step 4:** Tests → PASS.

### Task 9: Schalter und Status

**Files:**
- Create: `src/Service/SystemBackup/SystemBackupToggle.php`
- Create: `src/Service/SystemBackup/SystemBackupStatus.php`
- Create: `src/Service/SystemBackup/SystemBackupProbe.php`
- Modify: `src/Resources/config/config.xml` (`systemBackupEnabled`, bool, Default `false`, Karte „Systemsicherung“, Hinweis: wird im Tab geschaltet)
- Modify: `src/Resources/config/services.xml`
- Test: `tests/Unit/Service/SystemBackup/SystemBackupToggleTest.php`, `SystemBackupStatusTest.php`, `tests/Integration/Service/SystemBackupProbeTest.php`

**Interfaces:**
- Consumes: Tasks 5, 6, 8; `SystemConfigService`; Facility `ScheduleConfiguration::configure()`; Schedule lesen über `muwa_backup_schedule.repository` (Felder `enabled`, `cronExpression`, `timezone`).
- Produces:
  - `SystemBackupToggle::isEnabled(): bool`, `enable(): void`, `disable(): void`. `disable` merkt je verknüpfter Sicherung `active` und `schedule.enabled` in `savedActive`/`savedScheduleEnabled` und schaltet beides ab; `enable` stellt den gemerkten Zustand her (bei NULL: `true`), setzt die Merkfelder auf NULL; Cron/Zeitzone werden aus dem gelesenen Schedule unverändert an `configure` gegeben; Sicherungen ohne Repository werden übersprungen. `enable` wirft `SystemBackupException('MUWA_AGENT_SYSTEM_BACKUP_HOST_NOT_MOUNTED')`, wenn `HostEnvironment::isHostMounted()` false ist. Schreibt Facility-Repositories mit `SystemBackupWriteContext::mark`.
  - `SystemBackupStatus::collect(): array{hostMounted: bool, capability: bool, noNewPrivileges: bool, repositoryMount: bool}`.
  - `SystemBackupProbe::run(): array{readable: bool, exitCode: int, message: string}` — temporäres Repository unter `sys_get_temp_dir()`, `MuckiRestic\Library\Backup` mit Binary/Timeout wie Facility (`SettingsInterface::getOwnResticBinaryPath()`, `getResticTimeout()`), Quelle `/host/etc`; Exit 0 → readable, Exit 3 → nicht readable; Repository immer löschen (`finally`).

- [ ] **Step 1: Failing tests:**
  - Toggle: `testDisableRemembersAndSwitchesOff`, `testEnableRestoresRememberedState` (eine Sicherung war vorher in Facility inaktiv → bleibt inaktiv), `testEnableKeepsCronAndTimezone` (`15 4 * * *`, `Europe/Berlin` werden durchgereicht), `testEnableSkipsMissingRepository`, `testEnableRejectedWithoutHostMount`.
  - Status: `testCollectReadsEnvironment` (Fake-Roots).
  - Probe (Integration, übersprungen wenn kein restic-Binary): Fake-Host-Root mit lesbarer Datei → `readable = true`, temporäres Repository danach entfernt.
- [ ] **Step 2:** Tests → FAIL.
- [ ] **Step 3:** Implementieren. `SystemBackupProbe` und `SystemBackupStatus` bekommen `HostEnvironment` bzw. den Quellpfad injiziert, damit Tests Fake-Roots nutzen.
- [ ] **Step 4:** Tests → PASS.

### Task 10: Admin-API

**Files:**
- Create: `src/Controller/Admin/SystemBackupController.php`
- Modify: `src/Resources/config/services.xml`
- Test: `tests/Integration/Controller/SystemBackupControllerTest.php`

**Interfaces:**
- Consumes: Tasks 6, 8, 9.
- Produces (alle `_routeScope administration`, Präfix `/api/_action/muwa/agent/system-backup`):

| Methode, Pfad | ACL | Antwort |
|---|---|---|
| `GET ` (Basis) | `muwa_agent.viewer` | `{enabled, status, sets: [{id, setKey, hostPath, backupRepositoryId, repositoryName, repositoryMissing, provisioned, incomplete, lastBackupAt}], suggestions: {repositoryPath, restorePath} je Set}` |
| `POST /setup` | `muwa_agent.system_backup` + `muwa_backup_repository:create` (bei `link`: `:update`) | `{id}`; Fehler 400 `{errors:[{code, detail}]}` |
| `POST /toggle` `{enabled: bool}` | `muwa_agent.system_backup` + `muwa_backup_repository:update` | `{enabled}` |
| `POST /probe` | `muwa_agent.system_backup` | Probe-Ergebnis |
| `POST /{id}/reapply` | `muwa_agent.system_backup` + `muwa_backup_repository:update` | 204 |
| `DELETE /{id}` | `muwa_agent.system_backup` | 204 |

`incomplete` = `provisioned` und Repository ohne Quelle `/host…` in `backupPaths`. Passwortfelder nie in Antworten. Facility-Rechte im Controller per `$context->isAllowed()` prüfen, Fehler `MUWA_MISSING_PRIVILEGE` (403).

- [ ] **Step 1: Failing tests:** `testViewerCanReadState`, `testSetupRequiresSystemBackupPrivilege` (403), `testSetupRequiresFacilityCreatePrivilege` (403), `testSetupValidationError` (400 mit Code), `testResponseNeverContainsPassword`, `testToggleWithoutHostMountReturns400`.
- [ ] **Step 2:** Tests → FAIL.
- [ ] **Step 3:** Implementieren.
- [ ] **Step 4:** Tests → PASS.

### Task 11: Administration „Systemsicherung“

**Files:**
- Create: `src/Resources/app/administration/src/module/muwa-agent/page/muwa-agent-system-backup/index.js`, `muwa-agent-system-backup.html.twig`, `muwa-agent-system-backup.scss` (falls nötig)
- Create: `src/Resources/app/administration/src/module/muwa-agent/component/muwa-agent-system-backup-set/` (ein Block je Sicherung: Formular bzw. eingerichteter Zustand)
- Create: `src/Resources/app/administration/src/module/muwa-agent/service/muwa-agent-system-backup.api.service.js` (Muster der vorhandenen API-Services)
- Modify: `module/muwa-agent/index.js` (Route `systemBackup` unter `index`, Pfad `system-backup`, `privilege: 'muwa_agent.viewer'`; Komponenten registrieren)
- Modify: `module/muwa-agent/menu/index.js` und Übersichtsseite `page/muwa-agent-overview` (Eintrag „Systemsicherung“)
- Modify: `module/muwa-agent/acl/index.js` (Rolle mit Privileg `muwa_agent.system_backup` in `additional_permissions`, Abhängigkeit `muwa_agent.viewer`)
- Modify: `module/muwa-agent/snippet/de-DE.json`, `en-GB.json` (Block `muwa-agent.systemBackup`)
- Test: `tests/Unit/Administration/SystemBackupAdministrationTest.php` (Datei-basiert wie Facility `tests/Administration/LongTextAdministrationTest.php`)

**Interfaces:**
- Consumes: Routen aus Task 10.
- Produces: Seite gemäß Skizze im Spec (5.3): Schalter + Status + „Leserechte prüfen“; je Set Radio „Neu anlegen / restic-Repository übernehmen / verknüpfen“, Felder Repository-Pfad, Passwort (+ Wiederholung nur bei „neu“), Restore-Pfad (vorbelegt mit den Vorschlägen aus der API), bei „verknüpfen“ Auswahl eines Facility-Repositories; eingerichteter Zustand mit Link in die Facility-Detailseite, letzter Lauf, „Vorgaben erneut anwenden“ (nur bei `incomplete`), „Lösen“ (Bestätigungs-Modal ohne `:help-text`); „Weiteren Host-Pfad hinzufügen“; Hinweis zum Restore auf dem Host. Warnung, wenn `status.repositoryMount` false.

- [ ] **Step 1: Failing test:** Route und Privileg registriert; Template enthält Schalter, `probe`-Button, Radio mit drei Modi; Passwortwiederholung nur bei Modus `new` (`v-if`); keine `help-text` innerhalb `sw-modal`; ACL-Datei enthält `muwa_agent.system_backup`; Snippets de/en enthalten `title`, `toggleLabel`, `modeNew`, `modeTakeover`, `modeLink`, `restoreHint`, Fehlertexte für alle Codes aus Task 8/9.
- [ ] **Step 2:** Test → FAIL.
- [ ] **Step 3:** Implementieren.
- [ ] **Step 4:** Test → PASS; `ddev exec "SHOPWARE_SKIP_THEME_COMPILE=1 bin/build-administration.sh"`, `bin/console cache:clear`.
- [ ] **Step 5: Browser-Check** (Playwright, sw67): Tab öffnen, Konsole ohne Fehler; Status zeigt in sw67 „/host nicht eingehängt“ und der Schalter lässt sich nicht einschalten (sw67 hat kein `/host`); Sicherung `/etc` mit Modus „neu“ in ein Wegwerf-Repository unter `var/` einrichten → Facility-Repository `Host /etc` mit Quelle `/host/etc`, Excludes leer, Zeitplan `30 2 * * *` inaktiv; „Lösen“ → Eintrag weg, Facility-Repository bleibt; danach Wegwerf-Repository in Facility löschen.

### Task 12: Doku Agent-Plugin

**Files:**
- Modify: `README.md` (Abschnitt „Host system backup“: Voraussetzungen, Tab, Rechte, Sperre für `/host`-Quellen, Restore auf dem Host)
- Modify: `CHANGELOG.md` (`[0.5.0]`)
- Modify: `docs/host-system-backup/README.md` (durch die Fassung aus Task 3 ersetzen bzw. darauf verweisen)

- [ ] **Step 1:** Texte schreiben.
- [ ] **Step 2:** Volle Unit- und Integration-Suite des Agent-Plugins → OK; Facility-Unit-Suite → OK.

---

## Abschluss

- [ ] Nach Release von Facility `0.12.0` und Agent-Plugin `0.5.0`: im MuckiSafe-Dockerfile die Build-Args für die Plugin-Versionen (`AGENT_PLUGIN_VERSION` und die Facility-Version) anheben; das ist ein eigener Schritt nach den Releases, nicht vorher.
- [ ] Dem User je Repo die geänderten Dateien und die Testergebnisse berichten (keine Commits).
- [ ] End-to-End auf einem Linux-Docker-Host (nicht in sw67 möglich): Image aus Task 2 mit Agent-Plugin 0.5.0, Stack mit neuem Compose starten, im Tab `/etc` und `/var` einrichten, Probe grün, manueller Lauf beider Repositories ohne Exit 3. Als offener Punkt melden, falls kein Linux-Host verfügbar ist.
