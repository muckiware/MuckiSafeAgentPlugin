# Leserechte vorbereiten an der Einrichtung – Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** An einer Einrichtung startet „Leserechte jetzt setzen“ einen Agent-Job ohne Backup-Lauf und ohne Repository, der nur `filesystem.acl.read` + `filesystem.assert-readable` für die `grantRead`-Ordner ausführt – damit der Ordner danach im Facility-Browser wählbar ist.

**Architecture:** `muwa_agent_job` bekommt `kind` (`hook`/`prepare`); Prepare-Jobs haben weder Run noch Repository und laufen gegenüber dem Agent als Phase `pre` (kein Agent-Release). Jede Einrichtung bekommt eine eigene Prepare-Action in `muwa_agent_setup.prepare_action_id` (nicht in `action_ids`), die beim Speichern und – für Bestands-Einrichtungen – beim Start sichergestellt wird. Ein neuer Executor + Controller (ACL `muwa_agent.executor`) erzeugt den Job; der Admin pollt den Status in einem Modal.

**Tech Stack:** Shopware 6.6/6.7, PHP 8.3+, PHPUnit 11, MySQL 8.4 (Trigger statt CHECK), Vue (Shopware-Admin).

**Spec:** `docs/superpowers/specs/2026-12-10-setup-prepare-read-access-design.md` (freigegeben 10.12.2026)

## Global Constraints

- **Keine Commit-Schritte.** Branch `feat/setup-prepare-read-access` von `main` anlegen, alles uncommitted lassen; der User sichtet und committet selbst.
- **Nach jedem Task anhalten:** kurze Zusammenfassung (Dateien, Tests) und auf Freigabe des Users warten.
- **Version `v0.8.0`** (composer.json, CHANGELOG `## [0.8.0]`).
- `muckiware/facility-plugin` wird **nicht** geändert. Der Go-Agent (`agent/`) wird **nicht** geändert; Action-DSL bleibt v1.
- Prepare-Action enthält **nur** `filesystem.acl.read` und `filesystem.assert-readable` (nur Ordner mit `grantRead`, keine Destination-/Dump-/Command-Checks); Idempotenzklasse `safe`; `max_attempts` 3.
- Prepare-Job: `kind='prepare'`, `backup_run_id` und `facility_repository_id` `NULL`, `phase='pre'`; Idempotenz-Key `prepare:<setupId>:<Uuid::randomHex()>`; Phasen-Deadline = jetzt (DB-UTC) + `options.defaultTimeoutSeconds` der Einrichtung.
- Technischer Name der Prepare-Action über `ActionNameAllocator::allocate($shortName, 'prepare')` → `setup-<shortName>-prepare[-n]`; Label `<Einrichtungsname> (prepare)`.
- Actions werden nie gelöscht, nur deaktiviert.
- ACL beider neuen Routen: `muwa_agent.executor`. Button/Kontextmenü nur bei `acl.can('muwa_agent.executor')` **und** mind. einem Ordner mit `grantRead`.
- Start abgelehnt (409), wenn für die Einrichtung ein Prepare-Job oder für den Ziel-Agent **irgendein** Job in `queued|claimed|running|cancel_requested` ist (`SetupActionWriter::ACTIVE_JOB_STATUSES`).
- Kein `CHECK` für Kind-Kombinationen (MySQL-Fehler 3823 wegen FK-CASCADE auf `backup_run_id`) → Trigger.
- Admin: kein `:help-text` in `sw-modal` (Hinweise als `<p>`); Platzhalter per `$t(key, {...})`, nicht `$tc(key, 0, {...})`; Snippets DE + EN.
- Stil: `declare(strict_types=1)`, `final`, Constructor Promotion, `readonly`, Kopfkommentar wie bestehende Dateien.
- Tests nur per `ddev exec` aus `~/shopdev/sw6/sw67`, vorher **immer** `ddev mutagen sync`:
  `ddev exec "./vendor/bin/phpunit --configuration=custom/static-plugins/MuckiSafeAgentPlugin/phpunit.xml.dist --testsuite Unit"` (bzw. `Integration`, `--filter <Name>`).
- Nach Admin-Änderungen: `ddev exec bin/build-administration.sh` und `ddev exec bin/console cache:clear` (bei OOM siehe Memory „Admin-Build OOM“: reduzierte `var/plugins.json` + `SKIP_BUNDLE_DUMP`).

## Review Focus

1. **Bestands-Einrichtung aus 0.7.0** (`prepare_action_id` NULL) → Start erzeugt die Action und den Job, statt „nicht verfügbar“. → Task 5, `testStartCreatesPrepareActionForLegacySetup`.
2. **Ziel-Agent hat einen wartenden Hook-Job** (oder einen Prepare-Job einer anderen Einrichtung) → 409 `agent_busy`, kein Job angelegt. → Task 5, `testStartRejectsBusyAgent`.
3. **`grantRead` an allen Ordnern abgewählt, nachdem schon ein Prepare-Job lief** → Speichern deaktiviert die Action (kein FK-Fehler), `prepare_action_id` wird NULL, Start → 422 `prepare_not_available`. → Task 4, `testRemovingGrantReadDeactivatesPrepareAction`.
4. **Einrichtung löschen, während ihr Prepare-Job läuft** → 409 `job_running`, nichts gelöscht. → Task 4, `testDeleteBlockedByRunningPrepareJob`.
5. **Agent offline**: Job bleibt `queued` bis zur Deadline → Status `expired`, `claimed=false`; Modal zeigt „Agent nicht erreichbar?“. → Task 5, `testStatusReportsUnclaimedExpiredJob`; Task 6, `testPrepareModalMapsHints`.

---

### Task 1: Schema, DAL, Versionssprung

**Files:**
- Create: `src/Migration/Migration1796500000AddPrepareJobs.php`
- Create: `src/Core/Job/JobKind.php`
- Modify: `src/Core/Content/AgentJob/AgentJobDefinition.php`, `AgentJobEntity.php`
- Modify: `src/Core/Content/Setup/SetupDefinition.php`, `SetupEntity.php`
- Modify: `composer.json` (`"version": "v0.8.0"`)
- Test: `tests/Integration/Migration/PrepareJobMigrationTest.php`

**Interfaces:**
- Produces: `enum JobKind: string { case Hook = 'hook'; case Prepare = 'prepare'; }`; Spalten `muwa_agent_job.kind`, `muwa_agent_setup.prepare_action_id`; `AgentJobEntity::getKind(): string`, `SetupEntity::getPrepareActionId(): ?string`.

- [ ] **Step 1: Branch** `git switch -c feat/setup-prepare-read-access` (von `main`).
- [ ] **Step 2: Failing test** `PrepareJobMigrationTest` (Muster: `SetupMigrationTest`, Migration direkt ausführen):
  - `testExistingJobsBecomeHook`: Bestandszeile → `kind = 'hook'`.
  - `testMigrationIsIdempotent`: zweimal `update()` ohne Fehler.
  - `testTriggerRejectsInconsistentKinds` (Data Provider, `static`): `hook` ohne Run; `hook` ohne Repository; `prepare` mit Run; `prepare` mit Repository; `prepare` mit `phase='post'` → jeweils `DBALException` mit `Job kind does not match run, repository or phase`.
  - `testTriggerAcceptsPrepareJob`: `prepare`, beide NULL, `pre` → Insert ok.
  - `testKindIsImmutable`: `UPDATE ... SET kind='prepare'` → `Immutable job field cannot be changed`.
  - `testSetupHasPrepareActionColumn`: `prepare_action_id` existiert, nullable.
- [ ] **Step 3: Run** `--filter PrepareJobMigrationTest` → FAIL (Klasse fehlt).
- [ ] **Step 4: Migration** (`update()`; `updateDestructive()` leer; jeder Schritt per `information_schema` idempotent):
  - `backup_run_id`, `facility_repository_id` → `BINARY(16) NULL`.
  - `ADD COLUMN kind VARCHAR(16) NOT NULL DEFAULT 'hook' AFTER phase`; `CHECK chk_agent_job_kind (BINARY kind IN ('hook','prepare'))`.
  - Neuer Trigger `muwa_agent_job_kind_before_insert` (BEFORE INSERT): SIGNAL `45000` `'Job kind does not match run, repository or phase'` wenn `hook` und (Run NULL oder Repository NULL) bzw. `prepare` und (Run NOT NULL oder Repository NOT NULL oder `BINARY phase <> 'pre'`).
  - Neuer Trigger `muwa_agent_job_kind_immutable_before_update`: `NOT (OLD.kind <=> NEW.kind)` → SIGNAL `'Immutable job field cannot be changed'`.
  - Prüfen, dass der bestehende `muwa_agent_job_immutable_before_update` die nun nullable Spalten mit `<=>` vergleicht; falls `=`/`<>`: dort auf `<=>` umstellen (Trigger neu anlegen).
  - `muwa_agent_setup`: `ADD COLUMN prepare_action_id BINARY(16) NULL AFTER hook_ids`.
- [ ] **Step 5: DAL**: `AgentJobDefinition` – `Required` von `backupRunId`/`facilityRepositoryId` entfernen, `(new StringField('kind', 'kind'))->addFlags(new Required(), new Immutable(), new WriteProtected(Context::SYSTEM_SCOPE))`; Entity-Property + Getter. `SetupDefinition` – `new IdField('prepare_action_id', 'prepareActionId')`; Entity-Property + Getter/Setter.
- [ ] **Step 6: Version**: `composer.json` → `v0.8.0`; dann aus `~/shopdev/sw6/sw67`:
  `ddev composer update muckiware/mucki-safe-agent-plugin` → `composer.lock` zeigt `v0.8.0`;
  `ddev exec bin/console plugin:refresh && ddev exec bin/console plugin:update MuckiSafeAgentPlugin`;
  `ddev exec "DATABASE_URL=mysql://root:root@db:3306/db_test bin/console plugin:update MuckiSafeAgentPlugin"`;
  `ddev exec "APP_ENV=test bin/console cache:clear"`.
- [ ] **Step 7: Run** `ddev mutagen sync`, `--filter PrepareJobMigrationTest` → PASS; dann `--testsuite Integration --filter 'AgentSchemaTest|SetupMigrationTest'` → PASS.

---

### Task 2: `JobCreator::createPrepare`

**Files:**
- Modify: `src/Service/Job/JobCreator.php`
- Test: `tests/Integration/Service/Job/JobCreatorPrepareTest.php`

**Interfaces:**
- Consumes: `JobKind` (Task 1).
- Produces: `JobCreator::createPrepare(string $actionId, string $targetHostId, \DateTimeImmutable $availableAt, \DateTimeImmutable $phaseDeadline, string $idempotencyKey): string` (Job-ID hex). Wirft dieselben Ausnahmen wie `create()` (`RollbackActiveException`, `\InvalidArgumentException` für Host/Action/Capability).

- [ ] **Step 1: Failing tests** (Fixtures wie `ConcurrentClaimTest`):
  - `testCreatePrepareInsertsPrepareJob`: Zeile hat `kind='prepare'`, `backup_run_id IS NULL`, `facility_repository_id IS NULL`, `phase='pre'`, `max_attempts=3`, `idempotency_class='safe'`, `status='queued'`.
  - `testPrepareJobIsClaimedAsPre`: `JobClaimer` liefert den Job mit `phase === 'pre'` und gültigem Wire-Format (Validierung über `tests/Support/ProtocolSchemaValidator`).
  - `testCreatePrepareRespectsRollback`, `testCreatePrepareRejectsMissingCapability`.
  - `testHookCreateStillSetsKindHook`: `create()` → `kind='hook'`.
- [ ] **Step 2: Run** `--filter JobCreatorPrepareTest` → FAIL.
- [ ] **Step 3: Implement**: Gemeinsamen Rumpf von `create()` in eine private Methode mit `JobKind $kind, ?string $backupRunId, ?string $facilityRepositoryId` ziehen; `create()` bleibt in Signatur und Verhalten gleich (setzt `kind='hook'`). `createPrepare()` setzt `JobKind::Prepare`, Run/Repository `null`, Phase `JobPhase::Pre->value`, `maxAttempts` 3.
- [ ] **Step 4: Run** `--filter 'JobCreatorPrepareTest|ConcurrentClaimTest|BackupLifecycleTest|AgentRollbackTest'` → PASS.

---

### Task 3: `ActionBuilder::buildPrepare`

**Files:**
- Modify: `src/Service/Setup/ActionBuilder.php`
- Test: `tests/Unit/Service/Setup/ActionBuilderTest.php`

**Interfaces:**
- Produces: `ActionBuilder::buildPrepare(string $shortName, SetupInput $input): ?PhaseAction` – `null`, wenn kein Ordner `grantRead` hat; sonst `PhaseAction(JobPhase::Pre, <definition>, IdempotencyClass::Safe)`.

- [ ] **Step 1: Failing tests**:
  - `testBuildPrepareContainsOnlyAclAndChecks`: Blueprint mit zwei `grantRead`-Ordnern, Datenbank-Dump, Container-Command, Health-Check → Steps exakt `[acl.read(a), acl.read(b), assert-readable(folderCheck a), assert-readable(folderCheck b)]` (Aliase über `AliasNames`).
  - `testBuildPrepareSkipsFoldersWithoutGrantRead`: Ordner mit `grantRead=false` erscheint weder als ACL- noch als Check-Step.
  - `testBuildPrepareReturnsNullWithoutGrantRead`.
  - `testBuildPrepareIsSafe`: `idempotencyClass === IdempotencyClass::Safe`.
  - `testBuildIsUnchanged`: bestehender Snapshot (`SetupSnapshotTest`) bleibt grün.
- [ ] **Step 2: Run** `--testsuite Unit --filter ActionBuilderTest` → FAIL.
- [ ] **Step 3: Implement** mit vorhandenen Helfern (`$names->folderPath`, `$names->principal`, `$names->folderCheck`, `encode`); `build()` unverändert.
- [ ] **Step 4: Run** `--testsuite Unit --filter 'ActionBuilderTest|SetupSnapshotTest'` → PASS.

---

### Task 4: Prepare-Action im Einrichtungs-Lebenszyklus

**Files:**
- Modify: `src/Service/Setup/SetupActionWriter.php`, `SetupConfigurator.php`, `SetupCompiler.php`
- Test: `tests/Integration/Service/Setup/SetupConfiguratorTest.php`

**Interfaces:**
- Consumes: `ActionBuilder::buildPrepare` (Task 3), Spalte `prepare_action_id` (Task 1).
- Produces:
  - `SetupActionWriter::syncPrepare(string $shortName, string $name, SetupInput $input, ?PhaseAction $action, ?string $currentId): ?string` – speichert/aktualisiert (aktiv) oder deaktiviert bei `$action === null`; gibt die aktive Action-ID oder `null` zurück. `savePhase` dafür auf einen String-Namensteil (`'pre'|'post'|'finally'|'prepare'`) verallgemeinern; Label/Allocator nutzen ihn.
  - `SetupCompiler::storedInput(array $blueprint, array $values, array $options): SetupInput` (öffentlicher Wrapper um `input()`).
  - `SetupConfigurator::ensurePrepareAction(string $setupId): ?string` – eigene Transaktion, `load()` (um `name` und `prepareActionId` erweitern), `storedInput`, `buildPrepare`, `syncPrepare`, `prepare_action_id` schreiben; wirft `SETUP_NOT_FOUND`.
  - `save()` ruft `syncPrepare` und schreibt `prepare_action_id`; `delete()` bezieht die Prepare-Action in `assertNoActiveJobs` ein und deaktiviert sie.
  - `action_ids`, `SetupHookWriter`, `muwa-agent-setup-hooks` sehen die Prepare-Action nicht.

- [ ] **Step 1: Failing tests** in `SetupConfiguratorTest`:
  - `testSaveCreatesPrepareAction`: `prepare_action_id` gesetzt, Action aktiv, `technical_name = 'setup-<kürzel>-prepare'`, Label `'<Name> (prepare)'`, nicht in `action_ids`.
  - `testSaveWithHooksDoesNotAttachPrepare`: mit Hook-Ziel → `hook_ids` hat nur Phasen-Schlüssel.
  - `testRemovingGrantReadDeactivatesPrepareAction` (Review Focus 3): erst Prepare-Job (direkt per `createPrepare`, Status `succeeded`), dann alle `grantRead=false` speichern → Action `enabled=0`, `prepare_action_id` NULL, kein Fehler.
  - `testDeleteBlockedByRunningPrepareJob` (Review Focus 4): Prepare-Job `running` → `SetupException` `job_running`, Einrichtung existiert noch.
  - `testDeleteDeactivatesPrepareAction`.
  - `testEnsurePrepareActionForLegacySetup`: Zeile mit `prepare_action_id = NULL` → `ensurePrepareAction` liefert ID, Action aktiv; zweiter Aufruf liefert dieselbe ID.
- [ ] **Step 2: Run** `--filter SetupConfiguratorTest` → neue Tests FAIL.
- [ ] **Step 3: Implement** gemäß Interfaces.
- [ ] **Step 4: Run** `--filter 'SetupConfiguratorTest|SetupControllerHttpTest|RepositoryHookConfiguratorTest'` → PASS.

---

### Task 5: Executor, Status, Routen

**Files:**
- Create: `src/Service/Setup/SetupPrepareExecutor.php`
- Create: `src/Controller/Admin/SetupPrepareController.php`
- Modify: `src/Service/Setup/SetupException.php`, `src/Controller/Admin/SetupApiResponses.php`, `src/Resources/config/services.xml`
- Test: `tests/Integration/Controller/Admin/SetupPrepareControllerHttpTest.php`

**Interfaces:**
- Consumes: `SetupConfigurator::ensurePrepareAction` (Task 4), `JobCreator::createPrepare` (Task 2), `WakeupWriter::signal()`.
- Produces:
  - `SetupException`-Codes (+ Status in `SetupApiResponses::SETUP_STATUS`): `PREPARE_NOT_AVAILABLE = 'prepare_not_available'` (422), `PREPARE_RUNNING = 'prepare_running'` (409), `AGENT_BUSY = 'agent_busy'` (409), `AGENT_UNAVAILABLE = 'agent_unavailable'` (422), `ROLLBACK_ACTIVE = 'rollback_active'` (409), `PREPARE_JOB_NOT_FOUND = 'prepare_job_not_found'` (404).
  - `SetupPrepareExecutor::start(string $setupId, string $agentHostId): string` (Job-ID). Reihenfolge: `ensurePrepareAction` (→ `null` ⇒ `PREPARE_NOT_AVAILABLE`) → laufender Prepare-Job dieser Action ⇒ `PREPARE_RUNNING` → irgendein aktiver Job des Agents ⇒ `AGENT_BUSY` → `createPrepare` (`RollbackActiveException` ⇒ `ROLLBACK_ACTIVE`, `\InvalidArgumentException` ⇒ `AGENT_UNAVAILABLE`) → `signal()`.
  - `SetupPrepareExecutor::status(string $jobId): array{status: string, claimed: bool, resultCode: ?string, resultSummary: ?string, finishedAt: ?string}` – nur `kind='prepare'`, sonst `PREPARE_JOB_NOT_FOUND`.
  - Routen (ACL `muwa_agent.executor`, `Cache-Control: no-store`, Fehlerbehandlung über `SetupApiResponses`):
    `POST /api/_action/muwa/agent/setup/{id}/prepare` Body `{"agentHostId": "<hex>"}` → `{"jobId": "<hex>"}`;
    `GET /api/_action/muwa/agent/setup/prepare-job/{jobId}` → Status-Array. Ungültige IDs → 400 `invalid_request`.
  - Bekanntes, akzeptiertes Restrisiko (Spec): Busy-Prüfung und Job-Anlage sind nicht atomar.

- [ ] **Step 1: Failing HTTP tests** (Muster: `SetupControllerHttpTest`, `JobOutputControllerHttpTest`):
  - `testStartCreatesPrepareJob`: 200, Job `kind='prepare'`, Ziel-Agent korrekt.
  - `testStartCreatesPrepareActionForLegacySetup` (Review Focus 1).
  - `testStartRejectsBusyAgent` (Review Focus 2, Data Provider: wartender Hook-Job; Prepare-Job einer anderen Einrichtung) → 409 `agent_busy`, Jobanzahl unverändert.
  - `testStartRejectsSecondPrepare` → 409 `prepare_running`.
  - `testStartWithoutGrantRead` → 422 `prepare_not_available`.
  - `testStartRejectsRevokedAgent` → 422 `agent_unavailable`; `testStartDuringRollback` → 409 `rollback_active`.
  - `testRoutesRequireExecutor`: Nutzer nur mit `muwa_agent.editor` → 403 auf beiden Routen.
  - `testStatusReportsUnclaimedExpiredJob` (Review Focus 5): `status='expired'`, `claimed=false`.
  - `testStatusRejectsHookJob` → 404 `prepare_job_not_found`.
- [ ] **Step 2: Run** `--filter SetupPrepareControllerHttpTest` → FAIL.
- [ ] **Step 3: Implement** gemäß Interfaces; Service-Registrierung in `services.xml`.
- [ ] **Step 4: Run** `--testsuite Integration` → PASS (ganze Suite, da `SetupApiResponses` geteilt ist).

---

### Task 6: Admin – Modal, Einstiege, Snippets

**Files:**
- Create: `src/Resources/app/administration/src/module/muwa-agent/component/muwa-agent-setup-prepare-modal/{index.js,muwa-agent-setup-prepare-modal.html.twig}`
- Modify: `.../service/muwa-agent-setup-api.service.js` (`prepare(setupId, agentHostId)`, `prepareStatus(jobId)`)
- Modify: `.../page/muwa-agent-setup-list/` (Kontextmenü-Eintrag), `.../component/muwa-agent-setup-hooks/` (Block oben), `.../muwa-agent/index.js` (Komponente registrieren)
- Modify: `.../snippet/de-DE.json`, `en-GB.json`
- Test: `tests/Unit/Administration/SetupAdministrationTest.php`

**Interfaces:**
- Consumes: Routen aus Task 5.
- Produces: Komponente `muwa-agent-setup-prepare-modal`, Props `setup` (Objekt mit `id`, `name`, `agentHostId`, `blueprint`, `values`), Event `close`.

Verhalten:
- Agent-Auswahl wie in `muwa-agent-hook-modal`, vorbelegt mit `setup.agentHostId`. Liste der `grantRead`-Ordner (Bezeichnung + Host-Pfad, wie `muwa-agent-setup-result` sie darstellt).
- „Starten“ → `prepare()`; dann `prepareStatus()` alle 2000 ms bis Endstatus (`succeeded|failed|timed_out|expired|unknown`); Timer in `beforeUnmount` stoppen.
- Meldungen (DE wörtlich):
  - Erfolg: „Leserechte gesetzt. Der Ordner kann jetzt im Facility-Repository ausgewählt werden.“
  - `resultCode ∈ {action_rejected, policy_rejected, policy_unavailable}`: „Ist die aktuelle Policy auf dem Host installiert und neu geladen?“ + `resultSummary`.
  - `status ∈ {expired, timed_out}` und `claimed=false`: „Agent nicht erreichbar?“
  - 409 `agent_busy`: „Agent ist gerade beschäftigt, bitte später erneut.“; 409 `prepare_running`: „Für diese Einrichtung läuft bereits ein Vorbereitungs-Job.“
  - sonst `resultSummary` + Link „Ausgabe anzeigen“ (wie `muwa-agent-run-modal` über `jobOutput`).
- Sichtbarkeit Kontextmenü/Block: `acl.can('muwa_agent.executor')` und mind. ein Ordner mit `grantRead`; im Assistenten nur, wenn die Einrichtung schon gespeichert ist (`id` vorhanden). Block-Hinweis: „Danach den Ordner im Facility-Repository als Backup-Pfad auswählen.“

- [ ] **Step 1: Failing tests** in `SetupAdministrationTest` (Stil der vorhandenen Quelltext-Prüfungen):
  - `testPrepareModalRegistered`, `testPrepareApiServiceRoutes` (beide URLs).
  - `testPrepareEntriesAreExecutorGated` (Liste + Hooks-Schritt prüfen `muwa_agent.executor`).
  - `testPrepareModalMapsHints` (Review Focus 5): Template/JS enthält die Abbildung von `action_rejected|policy_rejected|policy_unavailable` und `claimed`.
  - `testNewFilesFollowAdminRules` um die neuen Dateien erweitern (kein `:help-text` in `sw-modal`, kein `$tc(…, 0, {…})`).
  - Snippet-Schlüssel in DE und EN vorhanden.
- [ ] **Step 2: Run** `--testsuite Unit --filter SetupAdministrationTest` → FAIL.
- [ ] **Step 3: Implement**.
- [ ] **Step 4: Run** Unit-Test → PASS; `ddev exec bin/build-administration.sh` ohne Fehler; `ddev exec bin/console cache:clear`.
- [ ] **Step 5: Manuell im Browser**: Einrichtung mit `grantRead`-Ordner → Kontextmenü „Leserechte jetzt setzen“ sichtbar (Admin), ohne `executor` nicht sichtbar; Modal öffnet, Agent vorbelegt.

---

### Task 7: Doku, CHANGELOG, Gesamtlauf

**Files:**
- Modify: `CHANGELOG.md`, `README.md`, `docs/configuration-guide.md` (Abschnitt Einrichtung / Actions und Hooks)

- [ ] **Step 1: CHANGELOG** `## [0.8.0]` über `[0.7.0]`: „Leserechte jetzt setzen“ an der Einrichtung (Job ohne Backup-Lauf, nur ACL + Lesbarkeitsprüfung, Berechtigung `executor`, abgelehnt bei beschäftigtem Agent); Schema: `muwa_agent_job.kind`, nullable Run/Repository, `muwa_agent_setup.prepare_action_id`; **Agent unverändert, 0.7.0 genügt**.
- [ ] **Step 2: Doku**: Schritt „Leserechte vorbereiten“ zwischen Policy-Installation und Hook-Zuweisung (Ablauf aus Spec §1, Punkte 1–5), inkl. der drei Fehlermeldungen.
- [ ] **Step 3: Gesamtlauf** `ddev mutagen sync`, dann `--testsuite Unit` und `--testsuite Integration` → PASS; `cd agent && go test ./...` → PASS (Nachweis, dass der Agent unberührt ist); `git diff --stat -- agent/` leer.
- [ ] **Step 4: E2E manuell (User)**: Host-Ordner ohne Rechte für `www-data` → Policy installieren → „Leserechte jetzt setzen“ → Ordner im Facility-Browser wählbar → Hooks zuweisen → Backup-Lauf ok.
- [ ] **Step 5: Bericht** an den User: geänderte Dateien, Testergebnisse, offene Punkte.
