# Einrichtungsassistent Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Ein Assistent im Agent-Modul führt per Vorlage (mitgeliefert oder selbst im Baukasten erstellt) durch die Einrichtung eines Dienstes, speichert Actions (optional Hooks) und liefert eine fertige Policy-YAML für `/etc/mucki-agent/policies/` samt Host-Befehlen.

**Architecture:** Ein PHP-Generator (`Service\Setup`) macht aus Blueprint (Struktur) + Werten + Optionen ein Policy-Array, eine YAML und Action-Definitionen je Phase. `SetupConfigurator` speichert Einrichtungen und schreibt Actions/Hooks ausschließlich über `ActionConfigurator`/`RepositoryHookConfigurator`. Der Admin ist reine Oberfläche über eigene `_action`-Routen. Ein Go-Test lädt die PHP-Snapshots mit dem echten Policy-Loader und Action-Validator.

**Tech Stack:** Shopware 6.6/6.7, PHP 8.3+, PHPUnit 11, `symfony/yaml`, Vue (Shopware-Admin, `sw-step-display`), Go 1.26 (Agent-Tests).

**Spec:** `docs/superpowers/specs/2026-12-06-setup-wizard-design.md` (freigegeben 06.12.2026)

## Global Constraints

- **Keine Commit-Schritte.** Der User committet selbst. Branch `feat/setup-wizard` von `main` anlegen, Änderungen uncommitted liegen lassen; am Ende Dateiliste und Verifikation berichten.
- Version bleibt `v0.6.0` (in `composer.json` schon gesetzt, noch nicht getaggt). Änderungen unter `## [Unreleased]` im CHANGELOG.
- Keine Änderungen am Go-Agenten außer neuen Testdateien/Testdaten. Keine Änderung der Action-DSL v1.
- Geheimnisse (DB-Passwörter) werden nie abgefragt, gespeichert, geloggt oder in YAML/`argv` geschrieben. Host-Befehle enthalten nur den Platzhalter `<PASSWORT EINTRAGEN>`.
- Actions werden nie gelöscht, nur deaktiviert (`enabled = false`) und aus `actionIds` entfernt.
- Fremde Hooks (nicht in `hookIds` der Einrichtung) werden nie ersetzt oder gelöscht.
- Konstanten aus dem Spec, wörtlich:
  - Alias-Regex `^[a-z][a-z0-9]*(-[a-z0-9]+)*$`, Alias ≤ 64, Kürzel ≤ 40 und Alias-Regex-konform
  - Aliase `<kürzel>-<rolle>`; Principal `<kürzel>-reader` (Vorgabe UID/GID 33); Dateiname `<kürzel>.yaml`
  - Action technischer Name `setup-<kürzel>-<phase>`, bei Kollision `setup-<kürzel>-<phase>-<n>` (nächstes freies n ≥ 2); Label `<Einrichtungsname> (<Phase>)`
  - Shell-Blacklist für `argv[0]`: `sh bash dash zsh ash ksh csh tcsh fish busybox env sudo su doas xargs python python3 perl ruby node php`
  - MariaDB-`argv`: `mariadb-dump --defaults-extra-file=/etc/mysql/backup.cnf --single-transaction --quick --routines --triggers --events --default-character-set=utf8mb4 --databases <db>` (MySQL: `mysqldump`, gleiche Argumente); PostgreSQL: `pg_dump --clean --if-exists --dbname=<db> --username=<user>`
  - Destination: `suffix` `.sql.gz`, `mode` `"0640"`, owner/group = Principal-UID/GID; Vorgaben `maximumBytes` 21474836480, `keep`/`maximumKeep` 10
  - Timeouts: Action-Default 600, -Maximum 1800; Hook-Budget = Default-Timeout, `finally` ≤ 600
  - Idempotenz: `non_retryable` sobald `file.write-pipeline`, `docker.container.exec` oder `file.retention` enthalten, sonst `safe`
  - Download `GET /api/_action/muwa/agent/setup/{id}/policy`, `text/yaml`, `Content-Disposition: attachment; filename="<kürzel>.yaml"`, `Cache-Control: no-store`
  - ACL: lesen `muwa_agent.viewer`, schreiben `muwa_agent.editor`; Ordner-Browser zusätzlich `muwa_agent.system_backup` **und** `values.sameHost = true`
- Admin: kein `:help-text` in `sw-modal` (Assistent und Baukasten sind Seiten); Platzhalter-Snippets per `$t(key, {...})`, nicht `$tc(key, 0, {...})`; DE und EN-Snippets.
- Stil: `declare(strict_types=1)`, `final`, Constructor Promotion, `readonly` wo möglich, Kopfkommentar wie bestehende Dateien.
- Tests nur per `ddev exec` aus `~/shopdev/sw6/sw67`; vorher immer `ddev mutagen sync`. Suite:
  `ddev exec "./vendor/bin/phpunit --configuration=custom/static-plugins/MuckiSafeAgentPlugin/phpunit.xml.dist --testsuite Unit"` (bzw. `Integration`, `--filter <Name>`).
  Go: `cd agent && go test ./internal/primitives/ -run <Name>`.
- Nach Admin-Änderungen: `ddev exec bin/build-administration.sh` und `ddev exec bin/console cache:clear`.

## Review Focus

1. **Kürzel einer gelöschten Einrichtung wird wiederverwendet**, ihre deaktivierten Actions `setup-<kürzel>-pre` existieren noch: neue Einrichtung muss `setup-<kürzel>-pre-2` bekommen, nicht `TECHNICAL_NAME_TAKEN`. → Task 7, `testReusedShortNameGetsCounterSuffix`.
2. **Hook-Schritt auf ein Repository, das schon einen fremden `pre`-Hook hat:** Abbruch vor jedem Schreibvorgang, fremder Hook unverändert, keine halbe Einrichtung. → Task 7, `testForeignHookAbortsWithoutWriting`.
3. **Erneutes Öffnen mit abgewähltem Health-Check, während ein `post`-Job läuft:** Fehler „läuft gerade“, nichts geändert. → Task 7, `testRunningJobBlocksPhaseRemoval`.
4. **Pfad mit Endslash, `..`, doppeltem `/` oder `/` selbst; Containername rein hex (`a1b2c3`); URL mit `user:pw@`; CIDR `10.0.0.1/8` (nicht kanonisch):** Validierungsfehler mit Feldname statt einer YAML, die der Agent ablehnt. → Task 3, `testRejectsInvalidHostValues` (Data Provider).
5. **Importierte Vorlage mit `argv[0] = "bash"` oder unbekanntem Key:** Import abgelehnt, nichts gespeichert. → Task 8, `testImportRejectsInvalidBlueprint`.

---

## Teil A — Backend

### Task 1: Schema, Entities, Write-Guard

**Files:**
- Create: `src/Migration/Migration1796400000CreateSetup.php`
- Create: `src/Core/Content/SetupTemplate/{SetupTemplateDefinition,SetupTemplateEntity,SetupTemplateCollection}.php`
- Create: `src/Core/Content/Setup/{SetupDefinition,SetupEntity,SetupCollection}.php`
- Modify: `src/Subscriber/AgentEntityWriteGuardSubscriber.php` (`GUARDED_ENTITIES` + beide neuen)
- Modify: `src/Resources/config/services.xml` (Definitionen registrieren)
- Modify: `src/Resources/app/administration/src/module/muwa-agent/acl/index.js` (viewer: `muwa_agent_setup:read`, `muwa_agent_setup_template:read`)
- Test: `tests/Integration/Migration/SetupMigrationTest.php`, Erweiterung des bestehenden Write-Guard-Tests

**Interfaces:**
- Produces: Tabellen/Entities
  - `muwa_agent_setup_template`: `id`, `technical_name` VARCHAR(64) UNIQUE, `label`, `description` LONGTEXT NULL, `built_in` TINYINT, `blueprint` JSON, `created_at`, `updated_at`
  - `muwa_agent_setup`: `id`, `name`, `short_name` VARCHAR(40) UNIQUE, `template_id` BINARY(16) NULL (FK `ON DELETE SET NULL`), `blueprint` JSON, `values` JSON, `options` JSON, `action_ids` JSON, `hook_ids` JSON, `facility_repository_id` BINARY(16) NULL, `agent_host_id` BINARY(16) NULL (FK auf `muwa_agent_host` `ON DELETE SET NULL`), `policy_hash` CHAR(64) NULL, `created_at`, `updated_at`
  - Entity-Namen `muwa_agent_setup_template`, `muwa_agent_setup`; DAL-Felder camelCase (`shortName`, `actionIds`, …)

- [ ] **Step 1:** Test schreiben: `SetupMigrationTest::testCreatesBothTables` (Spalten, `UNIQUE short_name`, `UNIQUE technical_name`, FK-Verhalten: Template löschen setzt `template_id` NULL) und `testMigrationIsIdempotent` (zweimal `update()`). Guard-Test: generischer DAL-`upsert` auf beide Entities im Admin-Scope wirft mit `VIOLATION_MESSAGE`.
- [ ] **Step 2:** Laufen lassen → FAIL (Klasse/Tabelle fehlt).
- [ ] **Step 3:** Migration (Stil wie `Migration1796298149CreateSystemBackup`, `CREATE TABLE IF NOT EXISTS`), Definitionen, Guard, services.xml, ACL umsetzen.
- [ ] **Step 4:** `plugin:update MuckiSafeAgentPlugin` für `db` und `db_test` (`DATABASE_URL=mysql://root:root@db:3306/db_test`); Tests → PASS.

### Task 2: Blueprint und BlueprintValidator

**Files:**
- Create: `src/Service/Setup/Blueprint/Blueprint.php` (+ `Folder.php`, `Database.php`, `ContainerCommand.php`, `HealthCheck.php`, `Runtime.php`)
- Create: `src/Service/Setup/PolicyRules.php`
- Create: `src/Service/Setup/BlueprintValidator.php`, `src/Service/Setup/SetupException.php`
- Create: `src/Resources/setup-templates/{nextcloud,immich,paperless-ngx,bitwarden,jellyfin,database-folders}.json`
- Test: `tests/Unit/Service/Setup/BlueprintValidatorTest.php`, `tests/Unit/Service/Setup/PolicyRulesTest.php`

**Interfaces:**
- Produces:
  - `SetupException extends \RuntimeException` mit `public readonly string $errorCode`, `public readonly array $fields` (Feldpfade wie `values.folders.data.path`); Codes als Konstanten: `INVALID_BLUEPRINT`, `INVALID_VALUES`, `SHORT_NAME_TAKEN`, `SETUP_NOT_FOUND`, `TEMPLATE_NOT_FOUND`, `TEMPLATE_READ_ONLY`, `HOOK_CONFLICT`, `JOB_RUNNING`.
  - `PolicyRules` (nur statische Funktionen): `isAlias(string): bool`, `isShortName(string): bool`, `isCleanAbsolutePath(string): bool` (absolut, kein `//`, kein `.`/`..`-Segment, kein Endslash, nicht `/`), `isRelativePath(string): bool`, `isContainerName(string): bool` (Docker-Namensregex `^[a-zA-Z0-9][a-zA-Z0-9_.-]*$`, nicht `^[0-9a-f]+$`), `argvError(list<string>): ?string`, `isUnit(string): bool` (`*.service`), `isCanonicalCidr(string): bool`, `isProbeUrl(string): bool`, `isUnprivilegedId(int): bool`.
  - `BlueprintValidator::validate(array $raw): Blueprint` wirft `SetupException(INVALID_BLUEPRINT, fields)`.
  - `Blueprint` (readonly): `int $version` (=1), `Runtime $runtime` (`kind: 'docker'|'systemd'`, `bool $stopDuringBackup`, `?string $defaultUnit`), `Database $database` (`engine: 'none'|'mariadb'|'mysql'|'postgresql'`, `?string $defaultDatabase`, `?string $defaultUser`, `dumpLocation: {kind:'own'} | {kind:'folder', folderKey, directory}`), `?ContainerCommand $containerCommand` (`list<string> argv`, `int timeoutSeconds`, `string outputFolderKey`, `string outputDirectory`, `string outputSuffix`), `list<Folder> $folders` (`key` alias-konform ≤ 12, `label`, `bool recursive`, `bool grantRead`, `list<string> requiredRelativePaths`, `bool largeTree`), `bool $foldersExtendable`, `?HealthCheck $healthCheck` (`phase: 'post'|'finally'`, `string defaultPath`, `list<int> expectedStatuses`, `array<int,string> locations`, `array<string,string|int|bool> jsonFields`), `?string $notice` (Freitext-Hinweis, z. B. Paperless-DB); `Blueprint::toArray(): array`.
  - Regeln: unbekannte Keys → Fehler; mindestens eines von DB ≠ none, `containerCommand`, Folder, `stopDuringBackup`; `healthCheck.phase = 'finally'` nur mit `stopDuringBackup`; `stopDuringBackup` nur mit `systemd`; Folder-Keys eindeutig; `dumpLocation.folderKey`/`outputFolderKey` verweisen auf existierenden Folder; `argvError()` muss null sein; Statuses aufsteigend, eindeutig, 100–599, 1–16 Stück.
  - SQLite-Regel aus dem Spec: Es gibt keine Engine `sqlite`. Der Baukasten (Task 12) bildet „SQLite“ als `runtime=systemd, stopDuringBackup=true` + Folder ab und sperrt die Kombination mit Docker in der UI; der Validator braucht dafür keine eigene Regel.

- [ ] **Step 1:** Tests schreiben:
  - `testBuiltInTemplatesAreValid` (Data Provider über `src/Resources/setup-templates/*.json`, alle sechs → `Blueprint`, `toArray()` round-trip identisch)
  - `testRejectsUnknownKey`, `testRejectsShellArgv` (`['bash','-c','x']` → Feld `containerCommand.argv`), `testRejectsFinallyHealthCheckWithoutStop`, `testRejectsStopWithDocker`, `testRejectsEmptyBlueprint`, `testRejectsDanglingFolderKey`
  - `PolicyRulesTest` mit Data Providern (static) für jede Funktion, inkl. `/srv/x/`, `/srv//x`, `/srv/../x`, `/`, `a1b2c3`, `nextcloud-db-1`, `10.0.0.1/8` (false), `10.0.0.0/8` (true), `2001:db8::/64`, `https://u:p@h/` (false), `https://h/#f` (false), 64/65-Zeichen-Alias.
- [ ] **Step 2:** → FAIL.
- [ ] **Step 3:** Implementieren. Die sechs JSON-Dateien bilden Spec §5.9 ab, Werte aus `examples/policies/*.yaml` (Nextcloud: Folder `data` rekursiv+`largeTree`, `config` mit `requiredRelativePaths: ["config.php"]`, Health-Check post `/status.php` `[200]` `jsonFields {installed:true, maintenance:false}`; Immich: Folder `upload`, `thumbs`, `encoded-video`… — Folder-Keys ≤ 12 Zeichen, daher `video`, `profile`; Dump in Folder `upload`, Directory `backups`; Paperless: vier Folder `grantRead:false`, Health-Check post `/` `[200,302]` `locations {302:"/accounts/login/?next=/"}`, `notice` zur Facility-DB-Sicherung; Bitwarden: `containerCommand` `["/backup-db.sh"]` 600 s, Folder `install` mit den Pflichtdateien aus `bitwarden-required-files`, Ausgabe `bwdata/mssql/backups` `.BAK`; Jellyfin: systemd `jellyfin.service` stop, Folder `data` (`.`, `data`, `data/jellyfin.db`) und `config` (`.`), Health-Check finally `/System/Info/Public` `[200]`; database-folders: docker, `mariadb`, `dumpLocation own`, ein Folder `data`, `foldersExtendable: true`).
- [ ] **Step 4:** → PASS.

### Task 3: Werte, Optionen, SetupValuesValidator

**Files:**
- Create: `src/Service/Setup/SetupInput.php`, `src/Service/Setup/SetupValuesValidator.php`
- Test: `tests/Unit/Service/Setup/SetupValuesValidatorTest.php`

**Interfaces:**
- Consumes: `Blueprint`, `PolicyRules`, `SetupException`.
- Produces: `SetupValuesValidator::validate(Blueprint $blueprint, array $values, array $options): SetupInput` (wirft `INVALID_VALUES` mit allen fehlerhaften Feldpfaden auf einmal).
  - `values`: `appContainer?` (nur wenn ein Container-Kommando ihn braucht), `dbContainer?`, `database?`, `dbUser?` (nur `postgresql`), `unit?`, `folders: map<key, {path}>`, `dumpPath?` (nur `dumpLocation own`), `healthUrl?`, `allowedIpRanges?: list<string>`, `principalUid` (Vorgabe 33), `principalGid` (Vorgabe 33), `sameHost: bool`.
  - `options`: `keep` (1–10000, ≤ `maximumKeep`), `maximumKeep` (1–10000), `maximumBytes` (1–1099511627776), `maxEntries: map<folderKey,int>` (1–10000000, Vorgabe 100000), `failOnError` (bool, Vorgabe true), `defaultTimeoutSeconds` (45–1800, Vorgabe 600), `maxTimeoutSeconds` (≥ default, ≤ 1800, Vorgabe 1800).
  - Bei `foldersExtendable` dürfen `values.folders` Keys enthalten, die nicht im Blueprint stehen; dann wird die Folder-Liste der *Einrichtungs*-Kopie erweitert: `SetupInput` trägt die effektive `Blueprint $blueprint`. Neue Folder bekommen `recursive:true, grantRead:true`, `label` aus `values.folders.<key>.label`.
  - `SetupInput` (readonly): `Blueprint $blueprint`, `array $values`, `array $options` (normalisiert, Vorgaben eingesetzt).

- [ ] **Step 1:** Tests: `testRejectsInvalidHostValues` (Data Provider aus Review Focus 4, erwartetes Feld je Fall), `testCollectsAllFieldErrors`, `testAppliesOptionDefaults`, `testKeepMustNotExceedMaximumKeep`, `testExtendableFoldersAddedToBlueprintCopy`, `testUnknownFolderRejectedWhenNotExtendable`, `testRejectsPrivilegedPrincipal` (0).
- [ ] **Step 2:** → FAIL. **Step 3:** implementieren. **Step 4:** → PASS.

### Task 4: PolicyBuilder und PolicyYamlRenderer

**Files:**
- Create: `src/Service/Setup/AliasNames.php`, `src/Service/Setup/PolicyBuilder.php`, `src/Service/Setup/PolicyYamlRenderer.php`
- Test: `tests/Unit/Service/Setup/PolicyBuilderTest.php`

**Interfaces:**
- Consumes: `SetupInput`.
- Produces:
  - `AliasNames` (readonly, `__construct(string $shortName)`): `principal()` → `<k>-reader`, `dbContainer()` → `<k>-db`, `appContainer()` → `<k>-app`, `dumpCommand()` → `<k>-db-dump`, `containerCommand()` → `<k>-backup`, `dumpPath()` → `<k>-dumps`, `dumpDestination()` → `<k>-db-dumps`, `dumpCheck()` → `<k>-db-dump-readable`, `folderPath(key)` → `<k>-<key>`, `folderCheck(key)` → `<k>-<key>-readable`, `commandOutputCheck()` → `<k>-backup-output`, `service()` → `<k>`, `endpoint()` → `<k>-health`. Bei `dumpLocation folder` ist `dumpDestination().pathAlias = folderPath(folderKey)`, `directory` = Blueprint-Directory, und es gibt keinen `dumpPath()`-Eintrag.
  - `PolicyBuilder::build(string $shortName, SetupInput $input): array` — Policy-Array mit `version: 1` und nur nicht-leeren Sektionen in der Reihenfolge `principals, services, containers, commands, paths, destinations, checks, endpoints`. Folder-Paths: `recursive` aus Blueprint, `maxEntries` nur wenn ≠ 100000. Folder-Checks: `recursive: true` wenn Folder rekursiv und ohne `requiredRelativePaths`, sonst `relativePaths`. Endpoint: `timeoutSeconds 120`, `intervalSeconds 2`, `expectedStatuses`, `allowedIpRanges`, optional `jsonFields`/`locations`.
  - `PolicyYamlRenderer::render(array $policy, string $setupName, \DateTimeImmutable $generatedAt, list<string> $hostCommands): string` — Kopfkommentar (je Zeile `# `): „Generated by MuckiSafe setup wizard“, Name, Datum `Y-m-d H:i T`, „Do not edit by hand: reopen the setup in the administration and download again.“, Leerzeile, die Host-Befehle; danach `Yaml::dump($policy, 6, 2, Yaml::DUMP_EMPTY_ARRAY_AS_SEQUENCE)`. `mode` muss als String in Anführungszeichen erscheinen (`mode: '0640'`), Endpoint-`locations` mit Integer-Keys.

- [ ] **Step 1:** Tests: `testAliasesStayWithin64Chars` (Kürzel mit 40 Zeichen, längste Rolle), `testNextcloudPolicyMatchesExpected` (Array-Vergleich gegen inline erwartetes Array mit Kürzel `nextcloud` und Werten aus `examples/policies/nextcloud.yaml`), `testImmichDumpLivesInsideUploadFolder`, `testOmitsEmptySections`, `testRenderedYamlParsesBackToPolicy` (`Yaml::parse(render(...)) === policy`), `testModeIsQuotedString`, `testHeaderCommentsEveryCommandLine`.
- [ ] **Step 2:** → FAIL. **Step 3:** implementieren. **Step 4:** → PASS.

### Task 5: ActionBuilder und HostInstructionsBuilder

**Files:**
- Create: `src/Service/Setup/ActionBuilder.php`, `src/Service/Setup/PhaseAction.php`, `src/Service/Setup/HostInstructionsBuilder.php`
- Test: `tests/Unit/Service/Setup/ActionBuilderTest.php`, `tests/Unit/Service/Setup/HostInstructionsBuilderTest.php`

**Interfaces:**
- Consumes: `SetupInput`, `AliasNames`, `ActionDefinitionValidator` (bestehend).
- Produces:
  - `PhaseAction` (readonly): `JobPhase $phase`, `string $definition` (JSON), `IdempotencyClass $idempotencyClass`.
  - `ActionBuilder::build(string $shortName, SetupInput $input): array<string, PhaseAction>` (Key = Phase-Wert). Reihenfolge `pre`: `service.control stop` → `docker.container.exec` → `file.write-pipeline` → `file.retention` → `filesystem.acl.read` je Folder mit `grantRead` → `filesystem.assert-readable` je Folder → Kommando-Output-Check → Dump-Check. `post`: `service.wait-http` (wenn `healthCheck.phase = post`). `finally`: `service.control start` + ggf. `service.wait-http` (nur bei `stopDuringBackup`). Leere Phasen fehlen im Ergebnis.
  - `HostInstructionsBuilder::build(string $shortName, SetupInput $input, bool $pathsChanged): list<array{title: string, commands: list<string>}>` — Titel als Snippet-Keys (`muwa-agent.setup.host.<step>`), Schritte in dieser Reihenfolge, nur wenn zutreffend: `dumpDirectory` (`sudo install -d -o <uid> -g <gid> -m 0750 <pfad>`), `credentials` (nur mariadb/mysql, Befehle aus Spec §5.6 mit Platzhalter, `secrets`-Verzeichnis als Geschwister des Dump-Verzeichnisses), `countEntries` (je `largeTree`-Folder `sudo find <pfad> | wc -l`), `install` (`sudo install -o root -g root -m 0644 <k>.yaml /etc/mucki-agent/policies/<k>.yaml`, `sudo mucki-agent config validate --config /etc/mucki-agent/config.yaml`, dann `sudo ./install.sh` wenn `$pathsChanged`, sonst `sudo systemctl reload mucki-agent`), `sources` (Liste der Folder-Pfade + Dump-Pfad, ohne Befehl).

- [ ] **Step 1:** Tests:
  - `testEveryBuiltInProducesValidActions` (Data Provider über die sechs Vorlagen mit Beispielwerten; jede Definition besteht `ActionDefinitionValidator`)
  - `testNextcloudPreOrderAndPostPhase`, `testJellyfinHasStopPreAndStartFinally`, `testPaperlessPreHasNoAclSteps`
  - `testIdempotencyClass` (Nextcloud pre `non_retryable`, Nextcloud post `safe`, Jellyfin pre `safe`)
  - `testRetentionUsesDestinationPathAlias` (Immich: `pathAlias = immich-upload`)
  - `testCredentialStepOnlyForMariadb`, `testInstructionsNeverContainSecrets` (keine Ausgabe enthält einen Wert aus `values`, der nach Passwort aussieht; Platzhalter vorhanden), `testReloadWhenPathsUnchanged`
- [ ] **Step 2:** → FAIL. **Step 3:** implementieren. **Step 4:** → PASS.

### Task 6: Mitgelieferte Vorlagen, Snapshots, Go-Kreuztest

**Files:**
- Create: `src/Migration/Migration1796400100SeedSetupTemplates.php`
- Create: `src/Service/Setup/SetupPreview.php`
- Create: `tests/Fixtures/setup/<template>/{input.json,policy.yaml,pre.json,post.json,finally.json}` (nur vorhandene Phasen)
- Create: `agent/internal/primitives/testdata/setup/` (Kopie der `policy.yaml` je Vorlage als `<template>.yaml`, Actions als `<template>-<phase>.json`)
- Create: `tests/Unit/Service/Setup/SetupSnapshotTest.php`, `tests/Integration/Migration/SeedSetupTemplatesTest.php`
- Create: `agent/internal/primitives/setup_generated_test.go`

**Interfaces:**
- Consumes: Tasks 2–5.
- Produces:
  - `SetupPreview::generate(string $shortName, string $name, SetupInput $input, \DateTimeImmutable $at, bool $pathsChanged): array{policy: array, yaml: string, actions: array<string, PhaseAction>, instructions: list<array>, policyHash: string}` — `policyHash` = SHA-256 hex der YAML **ohne** Kopfkommentar (damit Datum/Befehle den Vergleich nicht ändern).
  - Seed-Migration: upsert per `technical_name` (Datei-Basisname) mit `built_in = 1`, `label`/`description` aus der JSON (`"label"`/`"description"` als Top-Level-Felder neben `"blueprint"`). Überschreibt nur `built_in = 1`-Zeilen. Spätere Vorlagenänderungen = neue Migration, die dieselbe Methode aufruft (Methode `public static function seed(Connection): void`).
  - Fixture-`input.json`: `{shortName, name, values, options}`; `SetupSnapshotTest` erzeugt mit festem Datum, vergleicht `policy.yaml`/Actions **byte-genau** und prüft, dass die Dateien unter `agent/internal/primitives/testdata/setup/` identisch sind. Umgebungsvariable `MUWA_UPDATE_SNAPSHOTS=1` schreibt beide Orte neu (einziger Weg, Snapshots zu ändern).
  - Go-Test `TestGeneratedSetupPolicies`: kopiert alle `testdata/setup/*.yaml` in ein `t.TempDir()`-Unterverzeichnis (Modus 0644, Verzeichnis 0755, wie `writePolicy` in `policy_test.go`), schreibt eine `policy.yaml` mit `version: 1`, lädt mit `policy.LoadSources(policy.Sources{File, Directory}, PolicyDecoders())` → kein Fehler (prüft auch Alias-Eindeutigkeit über alle sechs Dateien). Dann für jede `*-<phase>.json`: `action.Decode` + `action.Validate` ohne Fehler, und jeder Alias-Wert eines Schritts existiert per `p.Entry(section, alias)` in der passenden Sektion (Mapping: `serviceAlias→services`, `endpointAlias→endpoints`, `containerAlias→containers`, `commandAlias`/`sourceCommandAlias→commands`, `destinationAlias`/`manifestAlias→destinations`, `pathAlias→paths`, `principalAlias→principals`, `checkAlias→checks`).

- [ ] **Step 1:** Fixture-Inputs für alle sechs Vorlagen anlegen (Kürzel = Vorlagenname bzw. `dbfolders`; Werte aus `examples/policies/*.yaml`), `SetupSnapshotTest` und `SeedSetupTemplatesTest::testSeedsSixBuiltInsAndKeepsUserTemplates` schreiben.
- [ ] **Step 2:** → FAIL. **Step 3:** `SetupPreview` und Seed-Migration implementieren; Snapshots mit `MUWA_UPDATE_SNAPSHOTS=1` erzeugen und **von Hand gegen `examples/policies` und `examples/actions` lesen** (Abweichungen nur bei Aliasnamen/Principal erlaubt).
- [ ] **Step 4:** PHP → PASS. Go-Test schreiben, `go test ./internal/primitives/ -run TestGeneratedSetupPolicies` → PASS. Negativprobe: in einer Kopie ein Alias doppelt → Go-Test FAIL, dann zurücksetzen.

### Task 7: SetupConfigurator

**Files:**
- Create: `src/Service/Setup/SetupConfigurator.php`, `src/Service/Setup/SetupDraft.php`, `src/Service/Setup/ActionNameAllocator.php`
- Modify: `src/Resources/config/services.xml`
- Test: `tests/Integration/Service/Setup/SetupConfiguratorTest.php`

**Interfaces:**
- Consumes: `SetupValuesValidator`, `SetupPreview`, `ActionConfigurator::save(ActionDraft)`, `ActionDraft::fromPayload(array)`, `RepositoryHookConfigurator::save(RepositoryHookDraft, Context)`/`delete(string, Context)`, `RepositoryHookDraft::fromPayload(array)`.
- Produces:
  - `SetupDraft::fromPayload(array): self` — Felder `id?`, `name`, `shortName`, `templateId?`, `blueprint` (Array, die Einrichtungs-Kopie), `values`, `options`, `hooks?: {facilityRepositoryId, agentHostId} | null`.
  - `SetupConfigurator::save(SetupDraft $draft, Context $context): array{id: string, actionIds: array<string,string>, hookIds: array<string,string>, preview: array}`
  - `SetupConfigurator::delete(string $id, Context $context): void`
  - `ActionNameAllocator::allocate(string $shortName, string $phase): string` — erster freier Name aus `setup-<k>-<phase>`, `-2`, `-3`, …
  - Ablauf `save` (eine DBAL-Transaktion): Kürzel prüfen (neu: frei, sonst `SHORT_NAME_TAKEN`; Update: unverändert, sonst `INVALID_VALUES` Feld `shortName`) → `BlueprintValidator` + `SetupValuesValidator` → `SetupPreview` → **Vorprüfungen vor jedem Schreiben**: (a) für jede wegfallende Phase und bei Repository-/Agent-Wechsel für jeden betroffenen Hook: kein Job mit Status `queued|claimed|running|cancel_requested` für die Action → sonst `JOB_RUNNING` mit Feld `phase.<p>`; (b) bei `hooks`: im Ziel-Repository existiert für keine benötigte Phase ein Hook, dessen ID nicht in `hookIds` steht → sonst `HOOK_CONFLICT` mit Feld `hooks.<phase>` → Actions je Phase anlegen (`allocate`, `enabled: true`) oder in place aktualisieren (bestehende ID, gleicher technischer Name; fehlt die Action in der DB → neu anlegen) → wegfallende Phasen: Hook löschen, Action mit `enabled: false` speichern, aus `actionIds` entfernen → Hooks: alte am vorherigen Repository löschen bei Wechsel, dann je Phase `RepositoryHookConfigurator::save` (`timeoutSeconds` = Default-Timeout, `finally` `min(.., 600)`, `failOnError` aus Optionen, `enabled: true`) → Zeile schreiben (`policy_hash` aus Preview).
  - `delete`: gleiche Job-Prüfung für alle Actions, Hooks löschen, Actions deaktivieren, Zeile löschen.

- [ ] **Step 1:** Tests (Integration, echte DB, Agent-Host/Facility-Repository per bestehenden Test-Helfern aus `tests/Support` anlegen):
  - `testCreatesActionsPerPhase` (Nextcloud → pre+post, technische Namen `setup-nextcloud-pre`/`-post`, Klassen laut Task 5)
  - `testReopenUpdatesActionsInPlace` (gleiche IDs, neue Definition)
  - `testRemovedPhaseDeactivatesAndDetachesAction`, `testReaddedPhaseGetsNewActionWithCounter`
  - `testReusedShortNameGetsCounterSuffix` (Review Focus 1)
  - `testForeignHookAbortsWithoutWriting` (Review Focus 2: keine neue Action, keine Setup-Zeile, fremder Hook unverändert)
  - `testRunningJobBlocksPhaseRemoval` (Review Focus 3)
  - `testRepositoryChangeMovesHooks`, `testDeleteRemovesHooksAndDeactivatesActions`, `testMissingActionIsRecreated`
  - `testShortNameImmutable`
- [ ] **Step 2:** → FAIL. **Step 3:** implementieren. **Step 4:** → PASS; bestehende Suites `Integration` komplett → PASS.

### Task 8: TemplateConfigurator mit Import/Export

**Files:**
- Create: `src/Service/Setup/TemplateConfigurator.php`
- Test: `tests/Integration/Service/Setup/TemplateConfiguratorTest.php`

**Interfaces:**
- Consumes: `BlueprintValidator`.
- Produces: `TemplateConfigurator::save(?string $id, string $technicalName, string $label, ?string $description, array $blueprint): string` (eigene Vorlagen; `built_in`-Ziel → `TEMPLATE_READ_ONLY`; technischer Name: `PolicyRules::isAlias`, eindeutig), `duplicate(string $id, string $technicalName, string $label): string`, `delete(string $id): void` (`built_in` → `TEMPLATE_READ_ONLY`; Einrichtungen behalten ihre Kopie, `template_id` wird NULL), `export(string $id): array{format: 'muckisafe-setup-template', version: 1, technicalName, label, description, blueprint}`, `import(array $document): string` (Format/Version prüfen, Blueprint validieren, technischer Name bei Kollision `-2`, `-3` …; Ergebnis immer `built_in = 0`).

- [ ] **Step 1:** Tests: `testCannotEditOrDeleteBuiltIn`, `testDuplicateBuiltInIsEditable`, `testExportImportRoundTrip`, `testImportRejectsInvalidBlueprint` (Review Focus 5: `argv[0] bash`; unbekannter Key → beides abgelehnt, keine Zeile), `testImportRenamesOnCollision`, `testDeleteKeepsSetupCopy`.
- [ ] **Step 2:** → FAIL. **Step 3:** implementieren. **Step 4:** → PASS.

### Task 9: Admin-API

**Files:**
- Create: `src/Controller/Admin/SetupController.php`
- Modify: `src/Resources/config/services.xml` (Controller, falls nicht per Attribut-Autoconfig)
- Test: `tests/Integration/Controller/Admin/SetupControllerHttpTest.php`

**Interfaces:**
- Consumes: `SetupConfigurator`, `TemplateConfigurator`, `SetupPreview`, `SetupValuesValidator`, `BlueprintValidator`.
- Produces (Präfix `/api/_action/muwa/agent/setup`, Fehlerform und `no-store` wie `ActionController::handle`; Body `{error: <code>, fields?: [...]}`, Status: `INVALID_*` 422, `SHORT_NAME_TAKEN`/`HOOK_CONFLICT`/`JOB_RUNNING` 409, `*_NOT_FOUND` 404, `TEMPLATE_READ_ONLY` 403):
  - `POST /preview` (editor) Body = `SetupDraft`-Payload ohne Speichern → `{yaml, actions: {phase: {definition, idempotencyClass}}, instructions, policyHash, pathsChanged}`; `pathsChanged` = Vergleich der `paths`/`destinations`-Sektionen mit der gespeicherten Einrichtung (neu: true)
  - `POST /` (editor) → Ergebnis von `SetupConfigurator::save`
  - `DELETE /{id}` (editor)
  - `GET /{id}/policy` (viewer) → YAML-Download (Header siehe Global Constraints), YAML wird aus gespeicherten Daten neu erzeugt
  - `POST /template` (editor), `POST /template/{id}/duplicate`, `DELETE /template/{id}`, `GET /template/{id}/export` (viewer, `application/json`, Download `<technicalName>.json`), `POST /template/import` (editor)
  - `POST /blueprint/validate` (editor) → `{valid: true, steps: [{phase, primitive, label}]}` für die Live-Vorschau im Baukasten (erzeugt mit Platzhalterwerten über `ActionBuilder`)

- [ ] **Step 1:** HTTP-Tests: je Route Erfolg + ACL (viewer darf nicht schreiben → 403), `testPolicyDownloadHeaders`, `testPreviewDoesNotPersist`, `testConflictReturns409WithFields`.
- [ ] **Step 2:** → FAIL. **Step 3:** implementieren. **Step 4:** → PASS.

## Teil B — Administration

Für die Admin-Tasks gilt das Muster von `tests/Unit/Administration/SystemBackupAdministrationTest.php` (dateibasierte PHP-Prüfungen, kein JS-Runtime) plus eine manuelle Browser-Prüfung im letzten Step. Pfad-Präfix: `src/Resources/app/administration/src/module/muwa-agent/`.

### Task 10: API-Service, Tab „Einrichtungen“, Listen

**Files:**
- Create: `service/muwa-agent-setup-api.service.js`, `page/muwa-agent-setup-list/{index.js,muwa-agent-setup-list.html.twig}`
- Modify: `index.js` (Route `setups`, Komponenten, Service), `page/muwa-agent-index/muwa-agent-index.html.twig` (Tab), `helper/main-menu.js`, `page/muwa-agent-action-list/muwa-agent-action-list.html.twig` (Button „Mit Assistent einrichten“), `snippet/{de-DE,en-GB}.json`
- Test: `tests/Unit/Administration/SetupAdministrationTest.php`

**Interfaces:**
- Produces: `muwaAgentSetupApiService` mit `preview(payload)`, `save(payload)`, `remove(id)`, `downloadPolicy(id)` (Blob → Datei), `saveTemplate(...)`, `duplicateTemplate(id, technicalName, label)`, `removeTemplate(id)`, `exportTemplate(id)`, `importTemplate(document)`, `validateBlueprint(blueprint)`; Routen `muwa.agent.index.setups`, `muwa.agent.setup.wizard` (`/setup/wizard/:id?`, Query `templateId`), `muwa.agent.setup.builder` (`/setup/builder/:id?`).
- Liste: Einrichtungen (Name, Vorlage, Agent, geändert, Aktionen Öffnen/YAML/Löschen mit Bestätigungsmodal und Host-Befehl zum Entfernen), darunter Vorlagen (Label, mitgeliefert ja/nein, Aktionen Assistent starten/Duplizieren/Bearbeiten/Export/Löschen; Bearbeiten/Löschen nur eigene) und Import-Button (`sw-file-input` für `.json`).

- [ ] **Step 1:** Test: Route/Komponenten/Service registriert, Tab im Index, alle Fehlercodes aus Task 9 haben DE- und EN-Snippets, `$tc(` mit drei Argumenten kommt in den neuen Dateien nicht vor, ACL-Gates (`acl.can('muwa_agent.editor')`) an allen Schreibbuttons.
- [ ] **Step 2:** → FAIL. **Step 3:** implementieren. **Step 4:** → PASS.

### Task 11: Assistent (Schritte 1–6, erneut öffnen)

**Files:**
- Create: `page/muwa-agent-setup-wizard/{index.js,muwa-agent-setup-wizard.html.twig,muwa-agent-setup-wizard.scss}`
- Create: `component/muwa-agent-setup-values/` (Schritt 3), `component/muwa-agent-setup-result/` (Schritt 5), `component/muwa-agent-setup-hooks/` (Schritt 6)
- Modify: `index.js`, Snippets
- Test: `tests/Unit/Administration/SetupAdministrationTest.php` (erweitern)

**Interfaces:**
- Consumes: `muwaAgentSetupApiService`, `muwa-agent-host-path-field`, DAL-Repositories `muwa_agent_setup_template`, `muwa_agent_setup`, `muwa_agent_host`, Facility `muwa_backup_repository`.
- Verhalten:
  - `sw-step-display` mit Schritten Vorlage / Grunddaten / Host-Werte / Optionen / Ergebnis / Hooks. Weiter nur, wenn `POST /preview` für den bisherigen Stand keine Feldfehler für die Felder dieses Schritts liefert; Feldfehler werden am Feld angezeigt (`:error`).
  - Schritt 1: Kacheln aller Vorlagen + Kachel „Eigene Vorlage erstellen“ (→ Baukasten mit `returnTo=wizard`).
  - Schritt 2: Name, Kürzel (Vorschlag = Vorlagen-`technicalName`, beim erneuten Öffnen `disabled`), Agent-Host (optional).
  - Schritt 3: nur benötigte Felder (siehe Task 3). Checkbox „Agent und MuckiSafe laufen auf demselben Host“ (`values.sameHost`); nur wenn gesetzt **und** `acl.can('muwa_agent.system_backup')`, wird für Pfade `muwa-agent-host-path-field` gerendert, sonst `sw-text-field`. Hinweistexte als `<p>` (kein `help-text`). `allowedIpRanges`-Vorschlag `127.0.0.0/8`, wenn URL-Host `localhost` oder `127.*`, sonst leer mit Hinweis „öffentliche IP des Hosts als /32“. Bei `foldersExtendable`: „Ordner hinzufügen“ (Key + Label + Pfad).
  - Schritt 4: Optionen mit Vorgaben.
  - Schritt 5: YAML-Vorschau (`<pre>`), beim erneuten Öffnen Zeilen-Diff gegen die gespeicherte YAML (einfacher LCS-Diff in `helper/line-diff.js`), Host-Befehle je Block mit Kopier-Button, Hinweis `install.sh` vs. `reload` aus `pathsChanged`, beim erneuten Öffnen Warnung zur Reihenfolge (Spec §5.8). Button „Speichern“ → `save`; danach „YAML herunterladen“ aktiv. `notice` der Vorlage anzeigen.
  - Schritt 6: optional; Repository- und Agent-Auswahl, „Hooks anlegen“ → `save` mit `hooks`; `HOOK_CONFLICT`/`JOB_RUNNING` je Phase anzeigen; „Überspringen“ beendet.
  - Erneut öffnen: `/setup/wizard/:id` lädt die Einrichtung (Blueprint-Kopie, Werte, Optionen, Hooks) und startet bei Schritt 3.

- [ ] **Step 1:** Test erweitern: Wizard-Route registriert, `muwa-agent-host-path-field` nur im Zweig mit `sameHost` und System-Backup-ACL (Regex auf Template), kein `help-text` in den neuen Twig-Dateien, `line-diff.js` existiert und exportiert `lineDiff`.
- [ ] **Step 2:** → FAIL. **Step 3:** implementieren. **Step 4:** → PASS.

### Task 12: Baukasten

**Files:**
- Create: `page/muwa-agent-setup-builder/{index.js,muwa-agent-setup-builder.html.twig}`
- Modify: `index.js`, Snippets
- Test: `tests/Unit/Administration/SetupAdministrationTest.php` (erweitern)

**Interfaces:**
- Consumes: `muwaAgentSetupApiService.validateBlueprint/saveTemplate`.
- Verhalten: Fragen in der Reihenfolge „Läuft als?“ (Docker / systemd + Unit-Vorgabe + „während Backup stoppen“) → „Datenbank?“ (keine / MariaDB / MySQL / PostgreSQL / SQLite) → „Eigenes Backup-Kommando im Container?“ (argv als Liste, Ausgabe-Ordner/Verzeichnis/Endung) → „Ordner“ (Liste mit Key/Label/rekursiv/„Lesbar machen“/Pflichtdateien/großer Baum; Schalter „in Einrichtungen erweiterbar“) → „Health-Check?“ (Pfad, Status, optional Redirect-Ziel, Phase nur `finally` wenn gestoppt). SQLite: bei Docker Hinweis aus Spec §5.2 und Speichern gesperrt; bei systemd wird SQLite als „stoppen = an“ + Hinweis „Datenbankdatei liegt in einem Ordner“ abgebildet (kein DB-Baustein). Rechts Live-Vorschau aus `validateBlueprint` (Klartext je Phase, keine Aliase), Feldfehler aus 422 am Feld. Speichern → `saveTemplate`; bei `returnTo=wizard` zurück in den Assistenten mit der neuen Vorlage.

- [ ] **Step 1:** Test: Route registriert, alle fünf Fragen-Abschnitte im Template vorhanden, Snippet für den SQLite-Docker-Hinweis in DE/EN.
- [ ] **Step 2:** → FAIL. **Step 3:** implementieren. **Step 4:** → PASS.

### Task 13: Hinweis auf verwaltete Actions, Doku, Gesamtprüfung

**Files:**
- Modify: `page/muwa-agent-action-detail/{index.js,muwa-agent-action-detail.html.twig}` (lädt `muwa_agent_setup` mit `actionIds` enthält die Action-ID → Hinweis „verwaltet von Einrichtung X“ + Link, Warnung „manuelle Änderungen werden beim nächsten Speichern der Einrichtung überschrieben“)
- Modify: `CHANGELOG.md` (`[Unreleased]` → Added), `README.md` (Abschnitt Einrichtungsassistent), `docs/configuration-guide.md` (Hinweis am Anfang)
- Test: `tests/Unit/Administration/SetupAdministrationTest.php` (Hinweis im Action-Detail)

- [ ] **Step 1:** Test für den Hinweis → FAIL; implementieren → PASS.
- [ ] **Step 2:** Doku ergänzen.
- [ ] **Step 3:** `ddev mutagen sync`; Suites `Unit` und `Integration` komplett → PASS; `go test ./...` im `agent/` → PASS; PHPStan (`ddev exec "vendor/bin/phpstan analyse -c custom/static-plugins/MuckiSafeAgentPlugin/phpstan.neon"`) → keine neuen Fehler.
- [ ] **Step 4:** `bin/build-administration.sh`, `cache:clear`; im Browser durchspielen: Nextcloud-Einrichtung mit Hooks anlegen, YAML herunterladen und gegen `tests/Fixtures/setup/nextcloud/policy.yaml` vergleichen (bis auf Werte/Kopf), Health-Check abwählen und erneut speichern (post-Action deaktiviert, Hook weg), eigene Vorlage im Baukasten erstellen, exportieren, löschen, importieren. Konsole ohne Fehler.
- [ ] **Step 5:** Dateiliste und Verifikationsergebnis an den User berichten (kein Commit).
