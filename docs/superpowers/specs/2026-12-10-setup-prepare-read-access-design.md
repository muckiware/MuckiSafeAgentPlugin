# Leserechte vorbereiten an der Einrichtung – Design

Datum: 2026-12-10 · Plugin: `muckiware/mucki-safe-agent-plugin` · Status: Entwurf

## 1. Absicht und Warum

Ein Host-Verzeichnis, auf das `www-data` noch kein Leserecht hat, lässt sich im
Facility-Repository nicht als Backup-Pfad auswählen: der Ordner-Browser von
`muckiware/facility-plugin` (`DirectoryBrowser`, `muwa-backup-repository-path-field`)
graut nicht lesbare Ordner aus. Das ist gewollt und bleibt so.

Die Leserechte setzt der Mucki-Agent (`filesystem.acl.read`). Das passiert heute
aber nur im `pre`-Hook eines Backup-Laufs, und ein Hook braucht ein fertiges
Facility-Repository. Daraus entsteht ein Henne-Ei-Problem: ohne Repository kein
Lauf, ohne Lauf keine Leserechte, ohne Leserechte kein Pfad im Repository.

Lösung: An der **Einrichtung** (Setup-Assistent) gibt es eine Aktion
**„Leserechte jetzt setzen“**. Sie schickt dem gewählten Agent einen eigenen Job,
der nur die Leserechte setzt und prüft – ohne Backup-Lauf, ohne Repository.
Danach ist der Ordner im Facility-Browser auswählbar.

Ablauf für den Nutzer:

1. Einrichtung im Assistenten anlegen, Policy herunterladen.
2. Policy auf dem Host installieren (`sudo ./install.sh` bzw. `systemctl reload`).
3. An der Einrichtung „Leserechte jetzt setzen“ → Agent wählen → Ergebnis abwarten.
4. Im Facility-Repository den Pfad über den Browser auswählen.
5. Hooks zuweisen (Schritt 6 des Assistenten), erster Backup-Lauf.

## 2. Ziele, Nicht-Ziele, Anti-Ziele

**Ziele**
- Leserechte für die Ordner einer Einrichtung setzen und beweisen, bevor es ein
  Repository oder einen Backup-Lauf gibt.
- Ergebnis sofort im Admin sichtbar (Erfolg oder verständlicher Fehler).
- Wiederholbar (z. B. nach Policy-Änderung oder neuem Ordner).

**Nicht-Ziele**
- Keine Änderung an `muckiware/facility-plugin` (weder Browser noch Speichern).
- Keine Änderung am Go-Agent und kein neues Agent-Release.
- Kein allgemeines „Action jetzt ausführen“ für beliebige Actions.
- Leserechte im regulären Lauf bleiben wie sie sind (`pre`-Hook setzt sie weiter
  bei jedem Lauf, z. B. für neue Dateien).

**Anti-Ziele** (wäre ein Fehlschlag, auch wenn es technisch läuft)
- Der Prepare-Job stoppt Dienste, erzeugt Dumps oder schreibt Daten – er darf nur
  `filesystem.acl.read` und `filesystem.assert-readable` enthalten.
- Prepare-Jobs tauchen als Backup-Läufe in der Lauf-Historie auf oder verfälschen
  Status/Statistik von Repositories.
- Bestehende Hook-Jobs verhalten sich anders als vorher.

## 3. Rahmenbedingungen (Ist-Zustand)

- `muwa_agent_job`: `backup_run_id` (FK, CASCADE) und `facility_repository_id`
  sind `NOT NULL`; `chk_agent_job_phase` erlaubt nur `pre|post|finally`;
  Trigger `muwa_agent_job_deadlines_before_insert` (Deadline-Formel) und
  `muwa_agent_job_immutable_before_update` (unveränderliche Felder);
  `uniq_active_agent` = ein aktiver Job pro Agent.
- `JobCreator::create()` verlangt Run- und Repository-ID.
- Der Go-Agent kennt weder Run noch Repository; er prüft nur
  `phase ∈ {pre, post, finally}` (`agent/internal/api/dto.go`).
- `ActionBuilder::preSteps()` erzeugt `filesystem.acl.read` je Ordner mit
  `grantRead` und danach die Checks (`checkSteps`).
- `muwa_agent_setup.action_ids` ist eine JSON-Map Phase → Action-ID,
  geschrieben über `SetupActionWriter`.
- Nach `git`-Regel des Users: nichts committen, der User sichtet den Diff.

## 4. Ansätze

| | Ansatz | Abwägung | Entscheidung |
|---|---|---|---|
| 1 | **Nur Shop**: Job ohne Run/Repository, neue Spalte `kind` (`hook`/`prepare`); gegenüber dem Agent läuft der Prepare-Job als Phase `pre`. | Kein Agent-Release, keine Host-Updates. Im Agent-Journal steht „pre“ statt „prepare“. | **Gewählt (User)** |
| 2 | Eigene Phase `prepare` auch im Agent/Protokoll | Eindeutig auf dem Host, aber neues Agent-Release, alle Hosts aktualisieren, Shop muss alte Agents erkennen. | verworfen |
| – | Schein-Backup-Lauf über den Hook-Weg | Braucht weiterhin ein Repository, falscher Eintrag in der Lauf-Historie. | verworfen |
| – | Auslöser auf dem Host (install.sh/Agent-Start) | Policy-`paths` kennen keinen Principal; Rechte würden ohne Protokoll im Shop vergeben. | verworfen (User wählte Admin/Einrichtung) |

## 5. Entscheidungen des Users

- Auslöser im **Admin an der Einrichtung**.
- **Variante 1**: nur Shop-Änderungen, Prepare-Job läuft gegenüber dem Agent als `pre`.
- Start nur mit **`muwa_agent.executor`**.
- Start wird **abgelehnt**, wenn der Ziel-Agent einen offenen Job hat.

## 6. Design

### 6.1 Datenmodell (Migration)

`muwa_agent_job`:
- `backup_run_id` → `NULL` erlaubt (`fk_agent_job_run` bleibt unverändert);
  `facility_repository_id` → `NULL` erlaubt (hat bewusst keinen FK, keine
  plugin-übergreifenden FKs zu Facility).
- Neue Spalte `kind VARCHAR(16) NOT NULL DEFAULT 'hook'`, Bestandszeilen = `hook`.
- `CHECK chk_agent_job_kind`: `kind IN ('hook','prepare')`.
- Die Kombinationsregel `kind='hook'` ⇒ Run und Repository `NOT NULL`,
  `kind='prepare'` ⇒ beide `NULL` und `phase='pre'` kommt **in den bestehenden
  Trigger `muwa_agent_job_deadlines_before_insert`** (SIGNAL 45000). Ein `CHECK`
  ist nicht möglich: MySQL verbietet CHECK auf Spalten mit referenzieller
  FK-Aktion (`backup_run_id`, CASCADE; Fehler 3823).
- Immutable-Trigger um `kind` (und die beiden nun nullable Spalten, mit `<=>`) ergänzen.
- `AgentJobDefinition`: `Required` an `backupRunId` (FkField) und
  `facilityRepositoryId` (IdField) entfernen, `kind` als `StringField`
  (Immutable, WriteProtected SYSTEM_SCOPE).

`muwa_agent_setup`: neue Spalte `prepare_action_id BINARY(16) NULL` (siehe 6.2),
im DAL als `IdField('prepare_action_id', 'prepareActionId')`.

Migration idempotent wie die bestehenden (Prüfung über `information_schema`),
`updateDestructive` leer.

### 6.2 Prepare-Action je Einrichtung

- `ActionBuilder` erzeugt zusätzlich eine Action **`prepare`** mit genau:
  je Ordner mit `grantRead` ein `filesystem.acl.read`, danach je dieser Ordner
  ein `filesystem.assert-readable` (Ordner-Checks; **keine** Destination-/Dump-Checks,
  denn Dumps existieren vor dem ersten Lauf nicht).
- Idempotenzklasse `safe`, Default-Timeout wie die `pre`-Action.
- Persistiert über `SetupActionWriter` wie die Phasen-Actions; technischer Name
  nach `ActionNameAllocator`: `setup-<shortName>-prepare` (ggf. mit Zähler-Suffix).
- Gespeichert in einer **eigenen Spalte** `muwa_agent_setup.prepare_action_id`
  (nullable), **nicht** in `action_ids`: dort wird jeder Schlüssel als `JobPhase`
  behandelt (`SetupHookWriter::attach()` → `JobPhase::from()`,
  `muwa-agent-setup-hooks` → `Object.keys(actionIds)`, `ActionBuilder::build()`).
  *(Entscheidung Claude.)* `ActionBuilder` bekommt dafür eine eigene Methode
  (z. B. `buildPrepare()`), `build()` bleibt unverändert.
- Lebenszyklus wie die Phasen-Actions: **nie löschen, nur deaktivieren**
  (Job-Historie, FK `RESTRICT`). Beim erneuten Speichern wird sie aktualisiert
  bzw. deaktiviert, wenn kein Ordner mehr `grantRead` hat; beim Löschen der
  Einrichtung deaktiviert.
- **Bestehende Einrichtungen** *(Entscheidung Claude)*: Kein Backfill. Der Executor
  erzeugt bzw. aktualisiert die Prepare-Action beim Start („ensure“), falls sie
  fehlt oder vom aktuellen Blueprint abweicht. Der Button richtet sich daher nach
  dem Blueprint (mind. ein Ordner mit `grantRead`), nicht nach der gespeicherten
  Action.
- Hat kein Ordner der Einrichtung `grantRead`, ist die Aktion im Admin ausgeblendet.

### 6.3 Job erzeugen

- Neuer Service `SetupPrepareExecutor` (o. ä.): lädt Einrichtung, stellt die
  Prepare-Action sicher (6.2), prüft, dass für dieselbe Einrichtung kein
  Prepare-Job mehr `queued|claimed|running|cancel_requested` ist (sonst 409
  „läuft bereits“) und dass der **Ziel-Agent keinen offenen Job** hat
  (`queued|claimed|running|cancel_requested`, egal welcher `kind`; sonst 409
  „Agent ist gerade beschäftigt, bitte später erneut“) *(Entscheidung User)*.
  Restrisiko akzeptiert: ein Backup, das während des Prepare-Jobs startet, wartet.
  Rollback-Sperre, Host-Status und Capabilities prüft
  `JobCreator` bereits – diese Prüfungen nutzen, nicht duplizieren.
- `JobCreator` bekommt einen zweiten Einstieg für `kind='prepare'` (Run/Repository
  `NULL`, Phase `pre`); der bestehende `create()` bleibt unverändert.
- Phasen-Budget: Default-Timeout der Prepare-Action (45–1800 s).
- `max_attempts` = 3 (`safe`). Idempotenz-Key `prepare:<setupId>:<neue UUID>`.
- Danach `WakeupWriter::signal()` wie beim Hook. **Kein** synchrones Warten im
  Request (`JobWaiter` nicht nutzen) – die Antwort liefert sofort die Job-ID.

### 6.4 API

- `POST /api/_action/muwa/agent/setup/{id}/prepare` Body `{ agentHostId }` →
  `{ jobId }`. ACL: **`muwa_agent.executor`** *(Entscheidung User)*; Button und
  Kontextmenü-Eintrag im Admin nur mit diesem Recht sichtbar.
- `GET /api/_action/muwa/agent/setup/prepare-job/{jobId}` → `{ status, resultCode,
  resultSummary, finishedAt }`, nur für Jobs `kind='prepare'`, ACL ebenfalls
  `muwa_agent.executor`.
- Details/Ausgabe über den bestehenden `JobOutputController`.

### 6.5 Admin

- **Einrichtungs-Liste**: Kontextmenü „Leserechte jetzt setzen“.
- **Assistent**: im Schritt 6 (Hooks) oben ein Block „Leserechte vorbereiten“ mit
  demselben Button und dem Hinweis, danach den Pfad im Facility-Repository zu wählen.
- Modal: Agent-Auswahl (vorbelegt mit `agentHostId` der Einrichtung, falls gesetzt),
  Liste der betroffenen Host-Ordner, Button „Starten“. Danach Status-Polling
  (alle 2 s) bis Endstatus. Endzustände:
  - `succeeded` → grüne Meldung „Leserechte gesetzt. Der Ordner kann jetzt im
    Facility-Repository ausgewählt werden.“
  - `failed` mit unbekanntem Alias/Policy-Fehler → Hinweis „Ist die aktuelle
    Policy auf dem Host installiert und neu geladen?“ plus `resultSummary`.
  - `expired`/`timed_out` ohne Claim → Hinweis „Agent nicht erreichbar?“.
  - sonst `resultSummary` und Link zur Ausgabe.
- Snippets de-DE/en-GB. In Modals kein `:help-text` (bekannter 6.7-Bug), Hinweise als `<p>`.

### 6.6 Bestehende Job-Logik

`JobClaimer`, `JobCompletion`, `JobTransitionGuard`, `JobReaper`, `JobDrainer`,
`FailureTailPruner` arbeiten über Job + Host und brauchen keine Run-Daten –
zu prüfen, aber keine Änderung erwartet. `BackupRunCoordinator`, Lauf-Liste und
alles, was über `backup_run_id` filtert, sieht Prepare-Jobs nicht (NULL).
`AgentEntityWriteGuardSubscriber` sperrt generische Writes auf `muwa_agent_job`
bereits vollständig – keine Änderung nötig.

### 6.7 Tests

- Migration: Bestandsjobs bekommen `kind='hook'`; der Insert-Trigger lehnt
  inkonsistente Kombinationen (kind/Run/Repository/Phase) ab.
- `SetupHookWriter` und `muwa-agent-setup-hooks` sehen die Prepare-Action nicht.
- `ActionBuilder`: Prepare-Action enthält nur `acl.read` + `assert-readable`,
  in der richtigen Reihenfolge; keine Action ohne `grantRead`-Ordner.
- `SetupPrepareExecutor`: Erfolg, doppelter Start (409), Agent beschäftigt (409),
  fehlendes `executor`-Recht (403), Rollback-Modus,
  fehlende Capability, widerrufener Agent.
- Claim-Kreuztest: Prepare-Job wird von `JobClaimer` mit Phase `pre` ausgeliefert
  und vom Agent-DTO akzeptiert.
- Bestehende Hook-Tests unverändert grün.
- E2E (manuell): Ordner ohne Rechte → Prepare → Ordner im Facility-Browser wählbar.

## 7. Dem Builder überlassen

- Name/Ort des neuen Services und Controllers.
- Genaue Polling-Implementierung im Admin.
- Ob die Status-Route einen eigenen Controller bekommt oder in `SetupController` liegt.

## 8. Doku

`docs/configuration-guide.md` (Abschnitt Einrichtung) und README: neuer Schritt
„Leserechte vorbereiten“ zwischen Policy-Installation und Hook-Zuweisung.
CHANGELOG-Eintrag.
