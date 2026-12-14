# Lesen per Capability statt ACL – Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Einrichtungen lesen ihre Daten per `CAP_DAC_READ_SEARCH` über `/host`-Quellen statt per ACL. `acl.read` erweitert keine sichtbaren Rechte mehr ohne Opt-in. Lücken werden gemeldet, Grants lassen sich zurücknehmen.

**Architecture:**
- **Agent:**
  - `acl.read` mit Überspringen-Regel, `widenMode`/`dryRun` und Bericht.
  - Neue Primitive `filesystem.acl.revoke`.
  - `assert-readable` mit optionalem Capability-Key in der Policy.
  - Strukturierte `stepReports` in der Job-Completion.
- **Plugin:**
  - Lesemodus pro Einrichtung (`read_mode`).
  - Compiler und Policy-Builder je Modus.
  - Wartungs-Actions (Prüfen, Lücken prüfen, Rücknahme mit Vorschau) über den Prepare-Job-Weg.
  - `/host`-Quellen schreibt ein eigener Writer mit Context-Markierung, der Guard kennt Einrichtungen.
  - Bestandsschutz beim Plugin-Update, Umstellen-Dialog, Admin-Badges.

**Tech Stack:** Go 1.24 (Linux, `golang.org/x/sys/unix`), Shopware 6.6/6.7, PHP 8.3+, PHPUnit 11, MySQL 8.4, Vue (Shopware-Admin).

**Spec:** `docs/superpowers/specs/2026-12-13-capability-read-access-design.md` (freigegeben 13.12.2026)

> **Ablauf:** Dieser Plan wird Task für Task abgearbeitet. Nach jedem Task wird angehalten. Den nächsten Task gibt der User jeweils ausdrücklich frei.

## Global Constraints

- **Keine Commit-Schritte.** Branch `feat/capability-read-access` von `main`, alles uncommitted; der User sichtet und committet selbst.
- **Task für Task, Freigabe durch den User:**
  - Immer nur **einen** Task abarbeiten (inklusive Review bei Subagent-driven).
  - Danach anhalten: kurze Zusammenfassung (geänderte Dateien, Testergebnisse, Abweichungen vom Plan).
  - Der nächste Task beginnt **erst nach ausdrücklicher Freigabe durch den User**. Kein automatisches Weiterlaufen, auch nicht bei grünen Tests.
  - Diffs per Kopie/`diff -u`, keine Snapshot-Commits.
- Plugin-Version **`v0.9.0`** (composer.json, CHANGELOG `## [0.9.0]`). Der Agent meldet neue Fähigkeiten über seine Primitive-Liste im Heartbeat (`capabilities` enthält `filesystem.acl.revoke`), das ist der Versionsnachweis für das Plugin.
- `muckiware/facility-plugin` wird **nicht** geändert. Action-DSL bleibt `version: 1` (neue Felder sind optional).
- Lesemodus `capability` genau dann, wenn `values.sameHost === true` **und** `HostEnvironment::isHostMounted()` **und** `hasReadCapabilityInBoundingSet()` **und** `!hasNoNewPrivileges()`. Sonst `acl`.
- Modusregel beim Speichern:
  - Neue Einrichtung: Modus nach obiger Regel.
  - Bestehende Einrichtung: behält ihren gespeicherten Modus. Ausnahme: `capability` → `acl`, wenn die Bedingungen fehlen (Warnung im Ergebnis).
  - `acl` → `capability` **nur** über „Auf Capability umstellen“.
- Quellen im Modus `capability`: **alle** Ordner der Blaupause + `values.dumpPath` bei `dumpLocation own`. Liegt ein Pfad unter einem anderen Quellpfad, wird nur der obere geschrieben. Facility-Pfad = `HostPath::toSource(<pfad>)`.
- `/host`-Quellen schreiben erfordert ACL `muwa_agent.system_backup` zusätzlich zu `muwa_agent.editor`.
- Lücken lassen `acl.read` **nicht** scheitern. Bericht: höchstens **50** Pfade, relativ zur Ordner-Wurzel.
- Rücknahme entfernt **nur** `user:<principal-uid>`. Fremde benannte Einträge, Hardlinks und Default-ACLs bleiben unverändert.
- Tests:
  - PHP nur per `ddev exec` aus `~/shopdev/sw6/sw67`, vorher **immer** `ddev mutagen sync`:
    `ddev exec "./vendor/bin/phpunit --configuration=custom/static-plugins/MuckiSafeAgentPlugin/phpunit.xml.dist --testsuite Unit"` (bzw. `Integration`, `--filter <Name>`).
  - Go nur im Container mit Mount des ganzen Plugin-Repos (aus dem Plugin-Root):
    `docker run --rm -v $PWD:/src -v gomodcache:/go/pkg/mod -w /src/agent golang:1.24-bookworm go test ./... -race` (plus `go vet ./...`).
- Admin: kein `:help-text` in `sw-modal` (Hinweise als `<p>`), Platzhalter per `$t(key, {...})`, Snippets DE + EN ohne `|` oder `@`. Nach Admin-Änderungen `ddev exec bin/build-administration.sh` + `ddev exec bin/console cache:clear` (bei OOM: reduzierte `var/plugins.json` + `SKIP_BUNDLE_DUMP`).
- Facility-Integrationssuite: Agent-Plugin in `db_test` vor der Facility-`phpunit.xml` deaktivieren (Memory).
- Stil: `declare(strict_types=1)`, `final`, Constructor Promotion, `readonly`, Kopfkommentar wie bestehende Dateien. Go: bestehende Muster (`resolve[...]`, `pathFailure`, descriptor-relativer Walker).

## Review Focus

1. **Alte Action ohne `widenMode` trifft neuen Agent:** Das würde stillschweigend überspringen, und Bestandsbackups verlören Daten. Erwartet: Das Plugin-Update schreibt alle Bestands-Actions mit `widenMode: true` neu. → Task 11, `testUpgradeRewritesActionsWithWidenMode`.
2. **Facility-Admin speichert ein Repository mit Einrichtungs-Quellen:** Facility schickt die `/host`-Pfade unverändert mit, das muss durchgehen. Ein zusätzlicher `/host`-Pfad muss abgelehnt werden. → Task 10, `testUnchangedSetupSourcesPassUnmarkedUpdate`, `testForeignHostPathOnSetupRepositoryIsRejected`.
3. **Rücknahme an einem Objekt mit fremdem Eintrag (`user:1000`):** Der Fremdeintrag bleibt, die Maske wird neu berechnet. An Hardlinks ändert sich nichts. → Task 4, `TestAclRevokeKeepsForeignEntries`, `TestAclRevokeSkipsHardlinks`.
4. **Alter Agent ohne `filesystem.acl.revoke`/`stepReports`:** Der Rücknahme-Start antwortet mit 422 `agent_outdated`. Eine Completion ohne `stepReports` wird wie bisher angenommen. → Task 8, `testRevokeRejectsOutdatedAgent`; Task 2, `testCompletionWithoutStepReportsStillAccepted`.
5. **Dump-Pfad liegt unter einem Ordner, oder zwei Ordner sind verschachtelt:** Erwartet wird nur der obere Pfad als Quelle, ohne Duplikate. → Task 9, `testNestedSourcesCollapseToTopPath`.

---

### Task 1: Agent – Schrittberichte in der Completion

**Files:**
- Modify: `agent/internal/api/dto.go` (`CompletionResult`), `agent/internal/executor/executor.go` (`StepContext`, `Execute`, `stepFailure`)
- Modify: `resources/schema/protocol/v1/job-complete-request.schema.json`
- Test: `agent/internal/executor/executor_test.go` (bestehend erweitern), `agent/internal/api/schema_test.go`/`wire_test.go`

**Interfaces:**
- Produces (Go):
  ```go
  type StepReport struct {
      Step        int      `json:"step"`        // 1-based
      Primitive   string   `json:"primitive"`   // "filesystem.acl.read" | "filesystem.acl.revoke"
      DryRun      bool     `json:"dryRun"`
      Visited     int64    `json:"visited"`
      Changed     int64    `json:"changed"`
      Skipped     int64    `json:"skipped"`
      ModeChanged int64    `json:"modeChanged"`
      ForeignKept int64    `json:"foreignKept"`
      Paths       []string `json:"paths"`       // ≤ 50, ≤ 1024 Zeichen je Pfad
  }
  // CompletionResult bekommt: StepReports []StepReport `json:"stepReports,omitempty"`
  // StepContext bekommt:      Report func(api.StepReport)  (setzt Step selbst aus Index)
  ```
- Schema: `stepReports` optional bei **jedem** Outcome, `maxItems` 64, Objekt mit `additionalProperties: false`, alle Felder required, Zahlen `minimum` 0, `primitive` als enum der zwei Namen.

- [ ] **Step 1: Branch** `git switch -c feat/capability-read-access`.
- [ ] **Step 2: Failing tests:**
  - `TestExecuteCollectsStepReportsOnSuccess`: Fake-Primitive ruft `step.Report(api.StepReport{Primitive: "filesystem.acl.read", Skipped: 2, Paths: []string{"a"}})` → Ergebnis `Outcome == "succeeded"`, `StepReports[0].Step == 1`, `Skipped == 2`.
  - `TestExecuteKeepsStepReportsOnFailure`: Report in Schritt 1, Schritt 2 scheitert → `StepReports` enthält den Bericht aus Schritt 1.
  - `TestStepReportPathsAreTruncated`: 60 Pfade → 50 übernommen; Pfad mit 2000 Zeichen → 1024.
  - Schema-Test: Completion `succeeded` mit `stepReports` gültig; unbekanntes Feld im Bericht ungültig.
- [ ] **Step 3: Run** Go-Testkommando → FAIL.
- [ ] **Step 4: Implementieren:**
  - Collector im Executor (Slice pro `Execute`).
  - Kürzung (50 Pfade, 1024 Runes) im Collector.
  - Pfade durch den `Redactor`.
  - Journal: Bestehende Persistenz übernimmt das Feld (das Struct wird verbatim serialisiert), kein Extra-Code.
- [ ] **Step 5: Run** Go-Testkommando + `go vet ./...` → PASS.

### Task 2: Plugin – Schema, DAL, Completion speichert Berichte

**Files:**
- Create: `src/Migration/Migration1796600000AddCapabilityReadAccess.php`
- Create: `src/Service/Setup/ReadMode.php` (`enum ReadMode: string { case Capability = 'capability'; case Acl = 'acl'; }`)
- Modify: `src/Core/Content/Setup/SetupDefinition.php`/`SetupEntity.php`, `AgentJobDefinition.php`/`AgentJobEntity.php`, `AgentBackupRunDefinition.php`/`AgentBackupRunEntity.php`
- Modify: `src/Api/JobCompleteRequest.php`, `src/Service/Job/JobCompleteRequestDecoder.php`, `NormalizedCompletion.php`, `OutputTailNormalizer.php`, `JobCompletion.php`
- Modify: `composer.json` (`"version": "v0.9.0"`)
- Test: `tests/Integration/Migration/CapabilityReadAccessMigrationTest.php`, `tests/Unit/Service/Job/JobCompleteRequestDecoderTest.php`, `tests/Integration/Service/Job/JobCompletionTest.php` (erweitern)

**Interfaces:**
- Produces:
  - Spalten:
    - `muwa_agent_setup.read_mode VARCHAR(16) NOT NULL DEFAULT 'acl'`
    - `muwa_agent_setup.backup_path_ids JSON NULL`
    - `muwa_agent_setup.maintenance_action_ids JSON NULL`
    - `muwa_agent_job.step_reports JSON NULL`
    - `muwa_agent_backup_run.read_gap_count INT NULL`
  - DAL-Felder: `readMode`, `backupPathIds`, `maintenanceActionIds`, `stepReports` (WriteProtected SYSTEM_SCOPE, ApiAware), `readGapCount` (WriteProtected SYSTEM_SCOPE).
  - `NormalizedCompletion::$stepReports` (`list<array<string,mixed>>`, leer wenn nicht gesendet).
- Fingerprint: `stepReports` geht in `CanonicalJson::hash` ein, **nur wenn nicht leer**. So bleiben Retries alter Agents byte-identisch.
- `JobCompletion::complete`: speichert `step_reports`. Hat der Job einen `backup_run_id`, erhöht er `read_gap_count = COALESCE(read_gap_count, 0) + Σ skipped` über Berichte mit `primitive = filesystem.acl.read` und `dryRun = false`. Das passiert in derselben Transaktion, nur wenn Σ > 0.

- [ ] **Step 1: Failing tests:**
  - Migration: Spalten existieren; Bestandszeilen `read_mode = 'acl'`; zweimal `update()` fehlerfrei.
  - Decoder: `stepReports` mit unbekanntem Feld → `JobCompletePayloadException`; 65 Einträge → Exception; gültiger Bericht wird durchgereicht.
  - `testCompletionStoresStepReportsAndGapCount`: Hook-Job mit Run, Bericht `skipped: 3` → Job-Spalte gesetzt, Run `read_gap_count = 3`; zweite Completion eines anderen Jobs desselben Runs `skipped: 2` → 5.
  - `testDryRunReportsDoNotCountAsGaps`.
  - `testCompletionWithoutStepReportsStillAccepted`: Fingerprint gleich wie vor der Änderung (fester Erwartungswert aus bestehendem Test).
- [ ] **Step 2: Run** `--filter 'CapabilityReadAccessMigrationTest|JobCompleteRequestDecoderTest|JobCompletionTest'` → FAIL.
- [ ] **Step 3: Implementieren**, Migrationsmuster wie `Migration1796500000AddPrepareJobs` (`hasColumn`-Guards).
- [ ] **Step 4: Plugin hochziehen:**
  ```bash
  ddev composer update muckiware/mucki-safe-agent-plugin
  ddev exec bin/console plugin:refresh && ddev exec bin/console plugin:update MuckiSafeAgentPlugin
  ddev exec "DATABASE_URL=mysql://root:root@db:3306/db_test bin/console plugin:update MuckiSafeAgentPlugin"
  ddev exec "APP_ENV=test bin/console cache:clear"
  ```
  Danach steht `v0.9.0` in `composer.lock`.
- [ ] **Step 5: Run** Filter aus Step 2 + `--filter 'AgentSchemaTest|PrepareJobMigrationTest'` → PASS.

### Task 3: Agent – `acl.read` überspringt, `widenMode`, `dryRun`, Bericht

**Files:**
- Modify: `agent/internal/primitives/acl_linux.go` (`grantRead`), `filesystem_acl_read.go` (`aclRead.Run`, `grantTree`), Walker-Callback falls nötig für „nicht hinabsteigen“
- Modify: `agent/internal/action/action.go` (Feldliste `filesystem.acl.read`)
- Modify: `resources/schema/action/v1/action.schema.json`, `docs/action-dsl-v1.md`
- Test: `agent/internal/primitives/filesystem_acl_read_test.go`, `agent/internal/action/action_test.go`

**Interfaces:**
- Step-Felder `filesystem.acl.read`: Pflicht `primitive`, `pathAlias`, `principalAlias`; optional `relativePath`, `widenMode` (bool), `dryRun` (bool).
- Ergebnis von `grantRead`: `type grantOutcome int` mit `grantUnchanged`, `grantChanged`, `grantSkipped`. Neue Signatur `grantRead(fd int, st *unix.Stat_t, principal principalEntry, widen, dryRun bool) (grantOutcome, error)`.
- Regel „sichtbarer Modus ändert sich“: Gruppenbits des Modus nach dem Schreiben ≠ `st.Mode & 0o070`. Nach dem Schreiben gilt: Maske, falls vorhanden, sonst `group::`. Ohne `widen` → `grantSkipped`, nichts schreiben.
- Übersprungener Ordner: Der Walker steigt nicht hinab, der Ordner zählt als ein `Skipped` mit Pfad `<rel>/` (Schrägstrich am Ende = Teilbaum).
- Bericht am Ende von `Run` über `step.Report` (Task 1), auch bei `dryRun`. `dryRun` schreibt nie und meldet `Changed` als „würde ändern“.

- [ ] **Step 1: Failing tests** (Linux, als root im Container, tmpfs/ext4 mit ACL wie bestehende Tests):
  - `TestAclReadSkipsPrivateFile`: Datei `0600` → Modus bleibt `0600`, keine ACL, Bericht `Skipped == 1`, `Paths == ["key"]`.
  - `TestAclReadSkipsPrivateDirectorySubtree`: Ordner `0700` mit Datei → Datei unverändert, Bericht-Pfad `"dir/"`.
  - `TestAclReadGrantsGroupReadableWithoutModeChange`: `0640` → Eintrag `user:33:r--`, Modus bleibt `0640`.
  - `TestAclReadWidenModeKeepsOldBehaviour`: `widenMode: true`, Datei `0600` → `0640` + Eintrag (wie 0.8.3).
  - `TestAclReadDryRunWritesNothing`: `0640`, `dryRun` → keine ACL, `Changed == 1`.
  - `TestAclReadReportsAtMost50Paths`: 60 private Dateien → `Skipped == 60`, 50 Pfade.
  - action: `widenMode: "yes"` → Fehler; unbekanntes Feld → Fehler.
- [ ] **Step 2: Run** Go-Testkommando → FAIL.
- [ ] **Step 3: Implementieren.** Schema und DSL-Doku um beide Felder ergänzen.
- [ ] **Step 4: Run** Go-Testkommando + `go vet` → PASS. Bestehende `setup_generated_test.go`/Referenztests müssen grün bleiben. Die Fixtures enthalten private Dateien? Dann gehört `widenMode: true` in die Fixture, nicht in den Code.

### Task 4: Agent – neue Primitive `filesystem.acl.revoke`

**Files:**
- Create: `agent/internal/primitives/filesystem_acl_revoke.go`, `filesystem_acl_revoke_test.go`
- Modify: `acl_linux.go` (`revokeUser`), `primitives.go` (Registry + Paketkommentar „nine“), `unsupported_other.go`, `agent/internal/action/action.go`
- Modify: `resources/schema/action/v1/action.schema.json`, `docs/action-dsl-v1.md`
- Test: wie oben + `action_test.go`

**Interfaces:**
- Step-Felder: Pflicht `primitive`, `pathAlias`, `principalAlias`; optional `relativePath`, `dryRun`.
- `func (a accessACL) revokeUser(uid uint32) (result accessACL, removed bool, remainingNamed int)`
- Je Objekt (gleicher Walker wie `acl.read`, ohne Überspringen-Regel):
  - Hardlink → unverändert.
  - Kein Eintrag → unverändert.
  - Eintrag entfernt und `remainingNamed == 0` → `unix.Fremovexattr(fd, aclXattr)`.
  - Sonst Maske = Vereinigung von `group::` + benannten Einträgen, ACL schreiben.
  - Zähler: `Changed`, `ModeChanged` (Gruppenbits vorher ≠ nachher), `ForeignKept` (benannte Fremdeinträge vorhanden). `Paths` = die ersten 50 Objekte mit `ModeChanged`.

- [ ] **Step 1: Failing tests:**
  - `TestAclRevokeRestoresPrivateMode`: Datei `0600` + `user:33:r--`, `mask::r--` (sichtbar `0640`) → danach `0600`, kein xattr.
  - `TestAclRevokeKeepsForeignEntries`: `user:33:r--`, `user:1000:rw-` → `user:1000` bleibt, Maske `rw-`, `ForeignKept == 1`.
  - `TestAclRevokeSkipsHardlinks`: Datei mit `nlink 2` und Eintrag → unverändert.
  - `TestAclRevokeDryRunWritesNothing`.
  - `TestAclRevokeLeavesDefaultAcl`: Ordner mit Default-ACL → Default bleibt.
  - action: gültiger Step, `dryRun: 1` ungültig.
  - Registry: `New(...)` enthält `"filesystem.acl.revoke"`.
- [ ] **Step 2: Run** → FAIL. **Step 3: Implementieren.** **Step 4: Run** Go-Testkommando + `go vet` → PASS.

### Task 5: Agent – `assert-readable` mit Capability

**Files:**
- Modify: `agent/internal/primitives/sections.go` (`checkEntry`, `decodeCheck`), `fs_linux.go` (`asPrincipal`/`switchIdentity`), `filesystem_assert_readable.go`
- Modify: `docs/configuration-guide.md` (Abschnitt `checks`)
- Test: `sections_test.go`, `filesystem_assert_readable_test.go`

**Interfaces:**
- Policy-Key `readCapability` an `checks`-Einträgen. Einziger erlaubter Wert `dacReadSearch`, andere Werte sind ein Decode-Fehler. Go: `ReadCapability string \`yaml:"readCapability"\``.
- `func asPrincipal(principal principalEntry, readSearch bool, fn func() error) error`. Bei `readSearch` hebt der gesperrte Thread nach `switchIdentity` per `unix.Capget`/`unix.Capset` `CAP_DAC_READ_SEARCH` ins effektive Set. Gelingt das nicht, gibt die Funktion einen Fehler zurück, kein stilles Weiterprüfen. Bestehende Aufrufer übergeben `false`.

- [ ] **Step 1: Failing tests:**
  - `TestDecodeCheckReadCapability`: `dacReadSearch` ok; `"all"` → Fehler.
  - `TestAssertReadableWithCapabilityReadsPrivateTree`: Ordner `0700`/Datei `0600`, Besitzer root, Principal 33, `readCapability` gesetzt → PASS.
  - `TestAssertReadableWithoutCapabilityStillFails`: gleicher Baum ohne Key → `verification_failed`.
- [ ] **Step 2: Run** → FAIL. **Step 3: Implementieren**, Doku ergänzen. **Step 4: Run** Go-Testkommando + `go vet` → PASS.

### Task 6: Plugin – Lesemodus bestimmen und Actions/Policy je Modus erzeugen

**Files:**
- Create: `src/Service/Setup/ReadModeResolver.php`
- Modify: `src/Service/Setup/SetupInput.php` (neues Feld), `SetupCompiler.php`, `ActionBuilder.php`, `PolicyBuilder.php`, `PolicyRules.php` (PHP-Spiegel der Go-Regeln), `SetupValuesValidator.php` (Option `widenMode`), `SetupConfigurator.php` (Modusregel, `writeRow`)
- Modify: `src/Resources/config/services.xml`
- Test: `tests/Unit/Service/Setup/{ReadModeResolverTest,ActionBuilderTest,PolicyBuilderTest,SetupValuesValidatorTest}.php`, `tests/Integration/Service/Setup/SetupConfiguratorTest.php`, Kreuztest PHP↔Go (bestehendes Muster für den Policy-Validator)

**Interfaces:**
- Consumes: `ReadMode` (Task 2), `HostEnvironment`.
- Produces:
  - `ReadModeResolver::resolve(array $values): ReadMode`
  - `SetupInput::$readMode` (`ReadMode`, Konstruktor-Parameter nach `$options`)
  - `SetupCompiler::compile(...)`: bekommt `ReadMode $readMode` als zusätzlichen letzten Parameter.
  - Option `options.widenMode`: `array<folderKey, bool>`. Fehlende Keys = `false`, unbekannte Keys sind ein Fehler `options.widenMode.<key>`. Im Modus `capability` wird sie gespeichert, aber ignoriert.
  - Compiler-Ausgabe:
    - `capability`: `preSteps` ohne `acl.read`. Checks (Ordner/Kommando/Dump) mit `readCapability: dacReadSearch`.
    - `acl`: `acl.read` je Ordner mit `grantRead`, mit `widenMode: true` genau für Ordner mit `options.widenMode[key] === true`. Ohne Option fehlt der Key im Step.
  - `SetupConfigurator::save`: Modus nach Global Constraints. Rückgabe ergänzt um `readMode` und `readModeDowngraded: bool`.

- [ ] **Step 1: Failing tests:**
  - Resolver: Tabelle der vier Bedingungen (Data Provider `static`) → nur alle erfüllt ergeben `Capability`.
  - `testCapabilityModeHasNoAclReadAndCapabilityChecks`
  - `testAclModeWidenModeOnlyForOptedFolders`
  - `testUnknownWidenModeKeyIsRejected`
  - Configurator:
    - `testNewSetupGetsResolvedMode`
    - `testExistingAclSetupStaysAclWhenCapable`
    - `testCapabilitySetupDowngradesWhenCapabilityMissing` (`readModeDowngraded === true`)
  - Kreuztest: generierte Policy mit `readCapability` wird vom Go-Validator akzeptiert.
- [ ] **Step 2: Run** `--filter 'ReadModeResolverTest|ActionBuilderTest|PolicyBuilderTest|SetupValuesValidatorTest|SetupConfiguratorTest'` → FAIL.
- [ ] **Step 3: Implementieren.** `HostEnvironment` in Tests über die vorhandene Test-Naht (Konstruktor-Pfade) stubben.
- [ ] **Step 4: Run** → PASS; danach `--testsuite Unit` → PASS.

### Task 7: Plugin – Wartungs-Actions

**Files:**
- Create: `src/Service/Setup/MaintenancePurpose.php`
- Modify: `ActionBuilder.php` (`buildPrepare` → `buildMaintenance`), `SetupActionWriter.php` (`syncPrepare` → `syncMaintenance`), `SetupConfigurator.php` (`ensurePrepareAction` → `ensureMaintenanceAction`, Löschen deaktiviert alle Wartungs-Actions)
- Test: `ActionBuilderTest`, `SetupConfiguratorTest`

**Interfaces:**
- `enum MaintenancePurpose: string { case Prepare = 'prepare'; case GapCheck = 'gapCheck'; case RevokePreview = 'revokePreview'; case Revoke = 'revoke'; }`
- `ActionBuilder::buildMaintenance(string $shortName, SetupInput $input, MaintenancePurpose $purpose): ?PhaseAction`. Je Zweck:
  - **`Prepare`:** `capability` → nur `assert-readable` aller Ordner-Checks; `acl` → wie bisher `acl.read` (mit `widenMode` je Option) + Checks. `null` ohne Ordner.
  - **`GapCheck`:** nur `acl`: `acl.read` mit `dryRun: true` für Ordner mit `grantRead`. `null` im Modus `capability`.
  - **`RevokePreview`/`Revoke`:** `acl.revoke` (mit/ohne `dryRun: true`) für **alle** Ordner + eigenen Dump-Pfad-Alias, falls vorhanden. Unabhängig vom Modus.
  - Idempotenzklasse `safe`.
- Speicherung: `Prepare` bleibt in `prepare_action_id`. Die anderen liegen in `maintenance_action_ids` (`{"gapCheck": id|null, "revokePreview": id, "revoke": id}`). Technische Namen über `ActionNameAllocator::allocate($shortName, '<purpose>')`, z. B. `setup-<kürzel>-revoke`.
- Job-Kind bleibt `prepare` (Wartungsjob ohne Run/Repository). Keine neue Trigger-/CHECK-Änderung.

- [ ] **Step 1: Failing tests:**
  - `testRevokeActionCoversAllFoldersRegardlessOfGrantRead` (Paperless-Blaupause, alle `grantRead: false`)
  - `testGapCheckOnlyInAclMode`
  - `testPrepareInCapabilityModeOnlyChecks`
  - Configurator:
    - `testSaveCreatesMaintenanceActions`
    - `testDeleteDeactivatesMaintenanceActions`
    - `testModeSwitchReplacesGapCheckByNull` (Action deaktiviert, ID `null`)
- [ ] **Step 2: Run** → FAIL. **Step 3: Implementieren.** **Step 4: Run** → PASS; Bestandstests der Prepare-Funktion (`SetupPrepareControllerHttpTest`) bleiben grün.

### Task 8: Plugin – Wartungsjobs starten und Berichte liefern

**Files:**
- Modify: `src/Service/Setup/SetupPrepareExecutor.php` (`start(setupId, agentHostId, MaintenancePurpose $purpose = MaintenancePurpose::Prepare)`, `status` liefert `stepReports`)
- Modify: `src/Controller/Admin/SetupPrepareController.php` (neue Route)
- Test: `tests/Integration/Controller/Admin/SetupPrepareControllerHttpTest.php`

**Interfaces:**
- Route `POST /api/_action/muwa/agent/setup/{id}/maintenance/{purpose}` (ACL `muwa_agent.executor`). `purpose` ∈ `prepare|gapCheck|revokePreview|revoke`, sonst 400. Antwort wie die Prepare-Route (`jobId`). Die bestehende `/prepare`-Route ruft `Prepare`.
- Fehler:
  - 422 `maintenance_not_available` (Action `null`)
  - 422 `agent_outdated` (Zweck `revoke*` oder `gapCheck`, und `agent_host.capabilities` enthält `filesystem.acl.revoke` nicht)
  - 409 wie bisher bei beschäftigtem Agent
- Status (`GET .../prepare-job/{jobId}`): zusätzlich `stepReports` (Array, leer wenn NULL).

- [ ] **Step 1: Failing tests:**
  - `testRevokePreviewStartsJob`
  - `testUnknownPurposeIs400`
  - `testRevokeRejectsOutdatedAgent`
  - `testGapCheckNotAvailableInCapabilityMode`
  - `testStatusReturnsStepReports`
- [ ] **Step 2: Run** → FAIL. **Step 3: Implementieren.** **Step 4: Run** → PASS.

### Task 9: Plugin – `/host`-Quellen ins Facility-Repository schreiben

**Files:**
- Create: `src/Service/Setup/SetupSourceWriter.php`, `src/Service/Setup/SetupWriteContext.php` (Muster `SystemBackupWriteContext`/`SystemBackupScope`)
- Modify: `SetupConfigurator.php` (nach `hooks->attach`, bei `detachAll`/Retarget/Löschen), `src/Controller/Admin/SetupController.php` (ACL-Prüfung)
- Test: `tests/Unit/Service/Setup/SetupSourceWriterTest.php`, `tests/Integration/Service/Setup/SetupSourceWriterTest.php`, `SetupConfiguratorTest`

**Interfaces:**
- `SetupSourceWriter::sourcePaths(SetupInput $input): list<string>`: Host-Pfade nach Global Constraints, verschachtelte zusammengefasst, sortiert.
- `SetupSourceWriter::write(string $repositoryId, list<string> $hostPaths, list<string> $ownedEntryIds): list<string>`: ersetzt nur eigene Einträge in `backupPaths` und gibt die neuen Eintrags-IDs zurück. Fremde Einträge bleiben in Reihenfolge erhalten, eigene folgen mit fortlaufender `position`, `compress: true`, `isDefault: false`.
- `SetupSourceWriter::remove(string $repositoryId, list<string> $ownedEntryIds): void`
- `SetupWriteContext::isMarked(Context): bool`. Die Markierung setzt nur `SetupSourceWriter` in einem frischen Context.
- Configurator: nur im Modus `capability` und mit Ziel-Repository. Speichert die IDs in `backup_path_ids`. Retarget entfernt sie im alten und schreibt sie im neuen Repository. Löschen und Moduswechsel auf `acl` entfernen sie.
- Controller: Speichern mit Hooks im Modus `capability` ohne `muwa_agent.system_backup` → 403 `missing_privilege` vor jedem Schreiben.

- [ ] **Step 1: Failing tests:**
  - `testNestedSourcesCollapseToTopPath` (Ordner `/srv/a`, `/srv/a/b`, Dump `/srv/a/dumps` → `['/srv/a']`)
  - `testOwnDumpPathOutsideFoldersIsSource`
  - `testWriteKeepsForeignEntries`
  - `testRetargetMovesSources`
  - `testDeleteRemovesSources`
  - `testAclModeWritesNoSources`
  - HTTP: `testCapabilityHooksRequireSystemBackupPrivilege`
- [ ] **Step 2: Run** → FAIL. **Step 3: Implementieren.** Damit markierte Writes durchgehen, nimmt dieser Task schon die eine Freigabe in `SystemBackupHostSourceGuardSubscriber::hostSourceDenied` auf: `$marked || SetupWriteContext::isMarked($context)`. Unmarkierte Updates und deren Tests folgen in Task 10. **Step 4: Run** → PASS.

### Task 10: Plugin – Guard kennt Einrichtungen

**Files:**
- Modify: `src/Subscriber/SystemBackupHostSourceGuardSubscriber.php` (Meldetext, Freigaben)
- Test: `tests/Integration/Subscriber/SystemBackupHostSourceGuardSubscriberTest.php` (erweitern)

**Interfaces:**
- Freigabe:
  - `SetupWriteContext::isMarked` → Insert/Update erlaubt.
  - Unmarkiertes Update eines Repositories, das in `muwa_agent_setup.facility_repository_id` einer Einrichtung mit `read_mode = 'capability'` steht → erlaubt, wenn **jeder** `/host`-Pfad des Payloads in `HostPath::toSource` der gespeicherten Quellpfade dieser Einrichtung liegt (exakter Vergleich).
  - Systemsicherungs-Regeln unverändert.
- `VIOLATION_MESSAGE`: `…reserved for the system backup or setups of MuckiSafe Agent.`

- [ ] **Step 1: Failing tests:**
  - `testMarkedSetupWritePasses`
  - `testUnchangedSetupSourcesPassUnmarkedUpdate`
  - `testForeignHostPathOnSetupRepositoryIsRejected`
  - `testAclSetupRepositoryGetsNoHostPaths`
  - `testRestorePathUnderHostStillRejectedWithSetupMarker`
- [ ] **Step 2: Run** → FAIL. **Step 3: Implementieren.** **Step 4: Run** → PASS, dann Task-9-Integrationstests erneut → PASS.

### Task 11: Plugin – Bestandsschutz beim Update und „Auf Capability umstellen“

**Files:**
- Create: `src/Service/Setup/ReadAccessUpgrade.php`, `src/Service/Setup/ReadModeConversion.php`
- Modify: `src/MuckiSafeAgentPlugin.php` (`update()`), `src/Controller/Admin/SetupController.php` (zwei Routen), `SetupConfigurator.php` (öffentliches Neuspeichern einer gespeicherten Einrichtung)
- Test: `tests/Integration/Service/Setup/{ReadAccessUpgradeTest,ReadModeConversionTest}.php`, `tests/Integration/Controller/Admin/SetupControllerHttpTest.php`

**Interfaces:**
- `SetupConfigurator::resave(string $id, array $optionsOverride, ?ReadMode $mode, Context $context): array`. Lädt die gespeicherte Einrichtung, mischt die Optionen und setzt den Modus (`null` = Modusregel). Läuft wie `save` (Transaktion, Hooks am bisherigen Ziel).
- `ReadAccessUpgrade::protectExistingSetups(Context $context): int`:
  - Für jede Einrichtung `options.widenMode[key] = true` für alle Ordner, Modus `acl`, `resave`.
  - Gibt die Anzahl zurück.
  - Aufruf in `update()`, wenn `UpdateContext::getCurrentPluginVersion()` < `0.9.0`.
  - Scheitert eine Einrichtung, wird geloggt und weitergemacht. Das Update bricht nicht ab.
  - Entscheidung im Plan: gilt für **alle** Bestandseinrichtungen. Auch die, die `capability` erfüllen könnten, bleiben bis zum Umstellen beim alten Verhalten. Sonst würde ihre alte Action auf dem neuen Agent überspringen.
- `ReadModeConversion::preview(string $setupId): array{possible: bool, reasons: list<string>, repositoryPaths: list<array{id: string, path: string, preselected: bool}>, sources: list<string>}`. `preselected` = Pfad gleich einem Quellpfad (Override-Konvention).
- `ReadModeConversion::convert(string $setupId, list<string> $replaceEntryIds, Context $context): array`. Entfernt die gewählten Einträge, `resave` mit `ReadMode::Capability`, danach schreibt `SetupSourceWriter` die Quellen. Gibt das `save`-Ergebnis mit neuer YAML zurück.
- Routen:
  - `GET  /api/_action/muwa/agent/setup/{id}/conversion` (ACL `muwa_agent.editor` + `muwa_agent.system_backup`)
  - `POST /api/_action/muwa/agent/setup/{id}/conversion` (Body `{"replaceEntryIds": [...]}`, gleiche ACL)
  - 422 `conversion_not_possible` mit `reasons`, wenn der Resolver nicht `Capability` liefert.

- [ ] **Step 1: Failing tests:**
  - `testUpgradeRewritesActionsWithWidenMode` (gespeicherte Pre-Action enthält danach `"widenMode":true` je Ordner)
  - `testUpgradeIsNoOpFrom090`
  - `testPreviewPreselectsOverridePaths`
  - `testConvertReplacesSelectedPathsAndWritesSources`
  - `testConvertRejectedWithoutCapability`
- [ ] **Step 2: Run** → FAIL. **Step 3: Implementieren.** **Step 4: Run** → PASS; `--testsuite Integration` → PASS.

### Task 12: Admin – Modus, Badges, Wartung, Umstellen, Opt-in

**Files:**
- Modify: `page/muwa-agent-setup-list` (Badges, Kontextmenü), `page/muwa-agent-setup-wizard` + `component/muwa-agent-setup-values` (Schritt „Optionen“: Schalter je Ordner, nur `acl`), `component/muwa-agent-setup-prepare-modal` (Zweck-Parameter, Berichtsanzeige, Rücknahme mit Vorschau → Bestätigen), `component/muwa-agent-setup-hooks` (Hinweis Quellen/Recht)
- Create: `component/muwa-agent-setup-conversion-modal/{index.js,muwa-agent-setup-conversion-modal.html.twig}`
- Modify: `service/muwa-agent-setup-api.service.js` (`startMaintenance(id, purpose)`, `conversionPreview(id)`, `convert(id, replaceEntryIds)`), `snippet/de-DE.json`, `snippet/en-GB.json`
- Modify: `src/Controller/Admin/SystemBackupController.php` bzw. Status-Service: Liste der `capability`-Einrichtungen, deren Bedingungen fehlen
- Test: `tests/Unit/Administration/SetupAdministrationTest.php` (Muster: Dateiinhalte/Snippet-Keys prüfen), Status-HTTP-Test

**Interfaces:**
- Badges (Snippet-Keys unter `muwa-agent.setup.readMode.*`):
  - `capability`: „Capability“
  - `acl`: „ACL (Notlösung)“
  - Warn-Badge, wenn irgendein `widenMode` true ist: „Erweitert Dateirechte auf dem Host“
  - Lücken-Badge aus dem neuesten Job der Pre-Action bzw. `gapCheck` mit `stepReports` (`Σ skipped`, Zeitpunkt, Link öffnet das Modal mit Pfaden)
  - Hinweis „Kann auf Capability umgestellt werden“, wenn Modus `acl` und Resolver `capability` liefern würde (Feld `convertible` in der Setup-Liste-API, im `SetupController` ergänzen)
- Kontextmenü (je `acl.can`):
  - „Zugriff prüfen“ (`capability`) / „Leserechte jetzt setzen“ (`acl`) → `prepare`
  - „Lücken prüfen“ (`acl`) → `gapCheck`
  - „Leserechte zurücknehmen“ → `revokePreview`, Bericht zeigen, Bestätigung mit Warntext (auch von Hand gesetzte Einträge der UID), dann `revoke`
  - „Auf Capability umstellen“ → Conversion-Modal: Pfadliste mit Checkboxen (vorausgewählt), Hinweise zu Policy-Reihenfolge, Snapshot-Gruppe, Override-Mount; danach Angebot „Leserechte zurücknehmen“
- Statusanzeige Systemsicherung: zusätzliche Warnliste „Einrichtungen im Modus Capability ohne Capability“.

- [ ] **Step 1: Failing tests:**
  - `SetupAdministrationTest`: Snippet-Keys DE+EN vorhanden, keine `|`/`@`; Conversion-Modal registriert; Prepare-Modal nutzt `startMaintenance`.
  - Status-HTTP: `testStatusListsCapabilitySetupsWithoutCapability`
  - Setup-Liste: `testListMarksConvertibleSetups`
- [ ] **Step 2: Run** → FAIL. **Step 3: Implementieren.** **Step 4: Run** → PASS; `ddev exec bin/build-administration.sh` ohne Fehler; `cache:clear`.
- [ ] **Step 5: Browser-Check durch den User** (Liste, Assistent Schritt Optionen/6, Rücknahme-Vorschau, Umstellen-Dialog), nur ansagen.

### Task 13: Doku, Changelog, Gesamtlauf

**Files:**
- Modify: `CHANGELOG.md` (`## [0.9.0]`), `README.md` (Lesemodi, Hinweis zu Geheimnissen und Besitzern mit eigenem `chmod`), `docs/configuration-guide.md` (Querverweise), `docs/host-system-backup/README.md` (Abgrenzung)
- Modify: `src/Service/Setup/HostInstructionsBuilder.php` (Agent ≥ 0.9.0 für `readCapability`/`acl.revoke`, Reihenfolge Plugin → Agent, Snapshot-Hinweis beim Umstellen)
- Hinweis für den User (nicht hier ändern): MuckiSafe-Repo `docs/*-backup-prep`, Override-Mounts nur noch für Agent auf anderem Host bzw. ohne Capability.

- [ ] **Step 1:** Test `HostInstructionsBuilderTest::testCapabilityModeNamesAgentVersion` → FAIL → implementieren → PASS.
- [ ] **Step 2: Gesamtlauf:**
  - `ddev mutagen sync`
  - `--testsuite Unit` und `--testsuite Integration` → PASS
  - Go-Testkommando + `go vet` → PASS
  - Facility-Integrationssuite (Agent in `db_test` vorher deaktivieren) → PASS, danach den Agent wieder aktivieren
- [ ] **Step 3:** Offene Punkte an den User:
  - E2E auf Hermes: Umstellen, Rücknahme, Schlüssel bleiben `0600`, erster Lauf liest per Capability
  - Doku im MuckiSafe-Repo
