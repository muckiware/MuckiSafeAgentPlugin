# Setup-Vorlage „Time Machine“ – Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Der Setup-Assistent bietet eine eingebaute Vorlage „Time Machine“, die den Samba-Container während der Sicherung stoppt und danach wieder startet.

**Architecture:** Eine neue JSON-Vorlage nutzt Blueprint, Generatoren und Agent unverändert. Eine neue Migration ruft das vorhandene `seed()` erneut auf, damit bestehende Installationen die Vorlage bekommen. Snapshot-Fixtures frieren Policy und Actions ein und prüfen sie mit dem echten Agent-Code.

**Tech Stack:** PHP 8.4 (DDEV), PHPUnit 11, Shopware 6.6/6.7, Go (Agent-Tests), JSON.

**Spec:** `docs/superpowers/specs/2026-12-29-timemachine-setup-template-design.md`

## Global Constraints

- Branch `feat/timemachine-setup-template`; nie direkt auf `main` pushen.
- Kein Code in `agent/` außer der erwarteten Policy-Anzahl im Test und den erzeugten Testdaten. Facility-Plugin bleibt unverändert.
- Technischer Name `timemachine`, Label `Time Machine`, Ordner-Key `backups`.
- Snapshots nur mit `MUWA_UPDATE_SNAPSHOTS=1` erzeugen, nie von Hand.
- Plugin-Version `v0.11.0`.
- Commit-Format `feat:` / `docs:`; keine echten Hostnamen, IPs oder Personennamen in Fixtures und Doku.

## Execution Mode

Dieser Abschnitt geht dem durchgehenden Ablauf der oben genannten Skills vor.

- Immer nur einen Task umsetzen, der Reihe nach, einschließlich Commit. Dann anhalten und berichten: Änderungen, Commit, Testergebnisse, Abweichungen.
- Der nächste Task beginnt erst nach ausdrücklicher Freigabe durch den User; sie gilt nur für diesen einen Task.

## Testbefehle

Unit-Tests, aus `~/shopdev/muckidrive` (startet DDEV bei Bedarf):

```bash
ddev exec "cd custom/static-plugins/MuckiSafeAgentPlugin && /var/www/html/vendor/bin/phpunit --testsuite Unit --no-progress -c phpunit.xml.dist"
```

Go, aus `agent/`: `go test ./internal/primitives -run TestGeneratedSetupPolicies`

Integration, aus dem Plugin-Ordner: `tests/Integration/run-shopware.sh --shopware v6.7.16.1 --mysql 8.4` (eigene Datenbank, nicht die von DDEV).

## Review Focus

- Eine eigene Vorlage des Betreibers mit dem Namen `timemachine` bleibt nach dem Update unverändert (Task 1).
- Ein Update auf einer Installation mit sechs Vorlagen ergänzt die siebte; ein zweiter Lauf erzeugt keine doppelte Zeile (Task 1).
- Ein Setup ohne Containernamen wird abgewiesen, statt ohne Stopp zu sichern (Task 1).
- Im Modus `capability` entsteht kein Schritt, der Rechte im Time-Machine-Ordner ändert, und keine rekursive Prüfung über das ganze Sparsebundle (Task 1).
- Im Modus `acl` bleibt `filesystem.acl.read` enthalten, damit Lücken gemeldet werden (Task 1).

---

### Task 1: Vorlage, Migration und Tests

**Files:**
- Create: `src/Resources/setup-templates/timemachine.json`
- Create: `src/Migration/Migration1798502400AddTimeMachineSetupTemplate.php`
- Create: `tests/Fixtures/setup/timemachine/input.json`
- Generated: `tests/Fixtures/setup/timemachine/{pre.json,finally.json,policy.yaml}`, `agent/internal/primitives/testdata/setup/timemachine{.yaml,-pre.json,-finally.json}`
- Modify: `agent/internal/primitives/setup_generated_test.go` (9 → 10 Policies, Bedingung und Meldung)
- Test: `tests/Unit/Service/Setup/{BlueprintValidatorTest,SetupSnapshotTest,ActionBuilderTest,PolicyBuilderTest}.php`, `tests/Integration/Migration/SeedSetupTemplatesTest.php`

**Interfaces:**
- Consumes: `Migration1796400100SeedSetupTemplates::seed(Connection $connection): void`
- Produces: eingebaute Vorlage mit `technical_name` `timemachine`

- [ ] **Step 1: Unit-Tests anpassen und ergänzen**

  - `BlueprintValidatorTest`: `testAllSixBuiltInTemplatesExist` → `testAllBuiltInTemplatesExist`, Liste endet mit `'paperless-ngx', 'timemachine'`.
  - `SetupSnapshotTest::testEveryTemplateHasAFixture`: `assertCount(7, self::templates())`.
  - `ActionBuilderTest`: Eintrag `'timemachine' => 'timemachine'` in `templates()`, in `values()`:

```php
'timemachine' => [
    'appContainer' => 'muckisafe-timemachine-1',
    'folders' => ['backups' => ['path' => '/mnt/backup/timemachine']],
],
```

  und zwei Tests:

```php
public function testTimeMachineStopsAndStartsOnlyTheSambaContainer(): void
{
    $actions = (new ActionBuilder())->build('timemachine', self::capabilityInput('timemachine'));

    self::assertSame(['pre', 'finally'], array_keys($actions));
    self::assertSame([
        ['primitive' => 'docker.container.control', 'containerAlias' => 'timemachine-app', 'operation' => 'stop'],
        ['primitive' => 'filesystem.assert-readable', 'checkAlias' => 'timemachine-backups-readable'],
    ], $this->decode($actions['pre']->definition)['steps']);
    self::assertSame([
        ['primitive' => 'docker.container.control', 'containerAlias' => 'timemachine-app', 'operation' => 'start'],
    ], $this->decode($actions['finally']->definition)['steps']);
}

public function testTimeMachineReportsGapsInAclMode(): void
{
    $actions = (new ActionBuilder())->build('timemachine', self::input('timemachine'));

    self::assertSame(
        ['docker.container.control', 'filesystem.acl.read', 'filesystem.assert-readable'],
        array_column($this->decode($actions['pre']->definition)['steps'], 'primitive')
    );
}
```

  - `PolicyBuilderTest`: Eintrag `'timemachine'` in `allTemplatePolicies()` mit denselben Werten, dazu zwei Tests:

```php
public function testTimeMachineChecksOnlyTheRootFolder(): void
{
    $values = ['appContainer' => 'muckisafe-timemachine-1', 'folders' => ['backups' => ['path' => '/mnt/backup/timemachine']]];
    $input = (new SetupValuesValidator())->validate(self::blueprint('timemachine'), $values, [], ReadMode::Capability);

    $policy = (new PolicyBuilder())->build('timemachine', $input);

    self::assertSame(['timemachine-app'], array_keys($policy['containers']));
    self::assertSame(['.'], $policy['checks']['timemachine-backups-readable']['relativePaths']);
    self::assertArrayNotHasKey('recursive', $policy['checks']['timemachine-backups-readable']);
}

public function testTimeMachineNeedsTheContainerName(): void
{
    $this->expectException(SetupException::class);

    self::input('timemachine', ['folders' => ['backups' => ['path' => '/mnt/backup/timemachine']]]);
}
```

- [ ] **Step 2: Integrationstest für die Migration ergänzen** in `SeedSetupTemplatesTest`

  - `NAMES` um `'timemachine'` erweitern, `testSeedsSixBuiltInsAndKeepsUserTemplates` → `testSeedsBuiltInsAndKeepsUserTemplates`, Gesamtzahl 7 → 8.
  - Zwei neue Tests:

```php
public function testUpdateAddsTimeMachineOnce(): void
{
    (new Migration1796400100SeedSetupTemplates())->update($this->connection);
    $this->connection->delete(self::TABLE, ['technical_name' => 'timemachine']);

    (new Migration1798502400AddTimeMachineSetupTemplate())->update($this->connection);
    (new Migration1798502400AddTimeMachineSetupTemplate())->update($this->connection);

    $rows = $this->connection->fetchFirstColumn('SELECT `built_in` FROM `' . self::TABLE . '` WHERE `technical_name` = \'timemachine\'');
    self::assertSame([1], array_map('intval', $rows));
}

public function testUpdateKeepsAnOwnTimeMachineTemplate(): void
{
    $this->insertTemplate('timemachine', 'Mine', 0, '{"keep":"me"}');

    (new Migration1798502400AddTimeMachineSetupTemplate())->update($this->connection);

    $row = $this->connection->fetchAssociative('SELECT `label`, `built_in` FROM `' . self::TABLE . '` WHERE `technical_name` = \'timemachine\'');
    self::assertIsArray($row);
    self::assertSame('Mine', $row['label']);
    self::assertSame(0, (int) $row['built_in']);
}
```

- [ ] **Step 3: Rot prüfen**

Unit-Tests ausführen. Expected: FAIL, weil `timemachine.json` fehlt (Vorlagenliste, Anzahl, neue Tests).

- [ ] **Step 4: Vorlage anlegen** – `src/Resources/setup-templates/timemachine.json`, Wortlaut und Schlüsselreihenfolge genau so (der Test vergleicht mit `Blueprint::toArray()`):

```json
{
  "label": "Time Machine",
  "description": "Time-Machine-Ziel aus dem MuckiSafe-Stack (docker-compose.timemachine.yml). Der Samba-Container wird während der Sicherung gestoppt und danach wieder gestartet. Container: meist muckisafe-timemachine-1. Ordner: der Host-Pfad aus TIME_MACHINE_PATH.",
  "blueprint": {
    "version": 1,
    "runtime": {
      "kind": "docker",
      "stopDuringBackup": true
    },
    "database": {
      "engine": "none"
    },
    "folders": [
      {
        "key": "backups",
        "label": "Time-Machine-Sicherungen",
        "recursive": true,
        "grantRead": true,
        "requiredRelativePaths": [
          "."
        ],
        "largeTree": false
      }
    ],
    "foldersExtendable": false,
    "notice": "Bestätige, dass Agent und MuckiSafe auf demselben Host laufen. Nur dann liest restic die Ordner ohne ACLs; mit ACLs bleiben sie unvollständig, weil Samba sie auf 0700 setzt. Trage den Ordner nicht zusätzlich unter Systemsicherung ein. Plane die Sicherung nachts: Solange der Container gestoppt ist, können die Macs nicht sichern, und ein laufendes Mac-Backup wird abgebrochen."
  }
}
```

- [ ] **Step 5: Fixture-Eingabe anlegen** – `tests/Fixtures/setup/timemachine/input.json`:

```json
{
  "readMode": "capability",
  "shortName": "timemachine",
  "name": "Time Machine",
  "values": {
    "appContainer": "muckisafe-timemachine-1",
    "folders": {
      "backups": {"path": "/mnt/backup/timemachine"}
    },
    "sameHost": true
  },
  "options": {"keep": 10, "maximumKeep": 10, "maximumBytes": 21474836480, "defaultTimeoutSeconds": 600}
}
```

- [ ] **Step 6: Migration anlegen** – `final class Migration1798502400AddTimeMachineSetupTemplate extends MigrationStep`

`getCreationTimestamp()` liefert `1798502400`, `update()` ruft nur `Migration1796400100SeedSetupTemplates::seed($connection)` auf, `updateDestructive()` ist leer. Dateikopf wie in den übrigen Migrationen. Der Docblock nennt den Grund: `seed()` ist auf bestehenden Installationen schon gelaufen.

- [ ] **Step 7: Snapshots erzeugen**

Unit-Testbefehl mit `MUWA_UPDATE_SNAPSHOTS=1` vor `/var/www/html/vendor/bin/phpunit`. Danach `git status --short`: Neu sind nur Dateien mit `timemachine` im Namen, kein bestehender Snapshot ist geändert. In `policy.yaml` steht unter `containers` nur `timemachine-app` mit `control`, unter `checks` `relativePaths: [.]` und `readCapability: dacReadSearch`.

- [ ] **Step 8: Go-Test anpassen und ausführen**

Vor der Änderung: FAIL mit `want 9 generated policies, got 10`. Beide Zahlen auf 10 setzen. Expected: `ok`.

- [ ] **Step 9: Alles ausführen**

Unit-Tests ohne `MUWA_UPDATE_SNAPSHOTS`, `go test ./...` in `agent/` und die Integrationstests. Expected: alle grün.

- [ ] **Step 10: Commit**

```bash
git add src tests agent
git commit -m "feat: add Time Machine setup template"
```

---

### Task 2: Plugin-Doku und Version

**Files:**
- Modify: `README.md` (Vorlagenliste im Abschnitt „Setup wizard“)
- Modify: `docs/configuration-guide.md` (Vorlagenliste im Hinweis am Anfang)
- Modify: `CHANGELOG.md`, `composer.json`

**Interfaces:**
- Consumes: Vorlage aus Task 1

- [ ] **Step 1:** In README und Guide „Time Machine“ in die Vorlagenlisten aufnehmen. In der README unter „Rules to know“ einen Punkt „**Time Machine.**“ ergänzen: stoppt nur den Samba-Container `timemachine` und nie `app`, `scheduler` oder `db`; Modus `capability` verwenden; Ordner nicht zusätzlich als Systemsicherung anlegen; ein laufendes Mac-Backup bricht ab, deshalb nachts sichern.
- [ ] **Step 2:** `composer.json` auf `v0.11.0`; CHANGELOG-Abschnitt `## [0.11.0]` über `## [0.10.1]` mit neuer Vorlage, neuer Migration und Agent-Mindestversion (0.9.0 für `capability`, 0.7.0 für `acl`).
- [ ] **Step 3:** `grep -n 'Time Machine' README.md docs/configuration-guide.md CHANGELOG.md` findet jede der drei Dateien; Unit-Tests grün.
- [ ] **Step 4: Commit**

```bash
git add README.md docs/configuration-guide.md CHANGELOG.md composer.json
git commit -m "docs: document the Time Machine setup template"
```

---

### Task 3: Anleitung im MuckiSafe-Repository

Anderes Repository: `~/shopdev/MuckiSafe`, neuer Branch `docs/time-machine-setup-template` vom frisch geholten `origin/main`.

**Files:**
- Modify: `docs/time-machine/README.md` („Wiring into MuckiSafe“, „Behavior and caveats“)
- Modify: `README.md` (Absatz „Protecting the backups with MuckiSafe“)
- Test: `tests/timemachine-wiring-test.sh`

**Interfaces:**
- Consumes: Vorlage „Time Machine“ ab Plugin `v0.11.0`

- [ ] **Step 1: Test erweitern:** `docs/time-machine/README.md` enthält `Mucki Agent > Setups`, `muckisafe-timemachine-1` und `0.11.0` und enthält `Stage 2 will stop` **nicht** mehr. Die bestehenden Prüfungen auf `host system backup` und `power loss` bleiben.
- [ ] **Step 2:** `bash tests/timemachine-wiring-test.sh` → FAIL.
- [ ] **Step 3:** Text ändern (Englisch):
  - Empfohlener Weg: Setup „Time Machine“, Plugin ab 0.11.0, installierter Host-Agent ab 0.9.0, eigenes Facility-Repository, nachts.
  - Alternative ohne Agent: „Systemsicherung“ wie bisher, ohne Stopp, mit dem Hinweis auf den „power loss“-Zustand.
  - Nur einen der beiden Wege nutzen.
- [ ] **Step 4:** `bash tests/timemachine-wiring-test.sh` → `Time Machine wiring tests passed`.
- [ ] **Step 5: Commit** `docs: recommend the Time Machine setup for backups`

---

### Task 4: Abnahme und Pull Requests

- [ ] **Step 1:** Alle Tests aus Task 1, Step 9 auf sauberem Checkout des Branches.
- [ ] **Step 2 (User, Linux-Host):** Setup „Time Machine“ anlegen, Policy installieren, Sicherung starten. Expected: `docker ps` zeigt den Container während der Sicherung nicht, danach wieder; restic endet mit Exit-Code 0; `app`, `scheduler` und `db` laufen durch.
- [ ] **Step 3 (User, Mac):** Backup in ein Testziel zurückspielen, das Sparsebundle am Mac öffnen und eine Datei wiederherstellen.
- [ ] **Step 4:** Nach Freigabe PR im Plugin gegen `main`, danach PR in MuckiSafe. Der MuckiSafe-PR wird erst gemergt, wenn Plugin `v0.11.0` veröffentlicht ist. Fehlen Step 2 oder 3, steht das in den PR-Beschreibungen.
