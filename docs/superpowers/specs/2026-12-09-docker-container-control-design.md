# Konzept: Primitive `docker.container.control`

Stand: 09.12.2026 · Status: freigegeben (alle Empfehlungen übernommen), umgesetzt

## Ziel-Umgebung

- Plugin: `muckiware/mucki-safe-agent-plugin` v0.6.0 (static-plugin in sw67)
- Shopware: `~6.6.10.14 || ~6.7.6`, PHP gemäß Plugin-`composer.json`
- Agent: Go-Binary `agent/` (Linux, läuft als `mucki-agent.service` auf dem Host,
  nutzt bereits `/usr/bin/docker` für `docker.container.exec` und `file.write-pipeline`)

## Anforderung

- Eine Action soll einen lokalen Docker-Container **stoppen, starten oder neu starten**
  können, z. B. App-Container vor dem Backup stoppen (`pre`) und danach wieder starten
  (`finally`), um konsistente Dateistände zu sichern.
- Gleiches Sicherheitsmodell wie die bestehenden Primitives: Die Action enthält nur
  Aliase und geschlossene Enums. Containername, Timeouts und Postconditions kommen
  ausschließlich aus der root-eigenen lokalen Policy.
- Nach jeder Operation wird der Ist-Zustand des Containers geprüft (nicht nur der
  Exit-Code des `docker`-Aufrufs).
- Heute geht das nur über eine selbstgebaute systemd-Wrapper-Unit
  (`configuration-guide.md` §6 „About maintenance mode“); das soll entfallen.

## Technischer Ansatz

Neues Primitive `docker.container.control`, analog zu `service.control`:

```json
{"primitive": "docker.container.control", "containerAlias": "nextcloud-app", "operation": "stop"}
```

- `operation` ∈ `start | stop | restart` (identisch zu `service.control`).
- Der Container wird über die bestehende Policy-Sektion `containers` aufgelöst.
  Steuerbar ist ein Container aber **nur**, wenn sein Eintrag einen optionalen
  `control`-Block hat (Opt-in). Ein Container, der nur für `docker exec` freigegeben
  ist, kann so nicht über eine Action gestoppt werden.
- Ausführung über die Docker-CLI (wie die bestehenden Primitives), kein direkter
  Socket-Zugriff, keine neue Go-Abhängigkeit:
  - `docker container inspect --format '{{json .State}}' <name>` (vorher/nachher)
  - `docker container stop --time <stopTimeoutSeconds> <name>`
  - `docker container start <name>`
  - `restart` = `stop` + Verifikation + `start` + Verifikation (nicht `docker restart`,
    damit beide Zustandsübergänge einzeln geprüft werden)

**Begründung:** eigene Sektion wäre Duplikat zu `containers`; ein Opt-in-Block hält die
Freigaben getrennt (exec ≠ lifecycle). CLI statt Docker-API passt zum vorhandenen
`executor.Command`/`runBounded`-Muster inkl. Timeouts, Redaction und Output-Tails.

### Policy-Erweiterung (`containers`)

```yaml
containers:
  nextcloud-app:
    name: nextcloud-app-1
    control:                      # optional; fehlt er -> policy_rejected
      stopTimeoutSeconds: 60      # 1..1800, wird an docker stop --time übergeben (+15 s Puffer für den Aufruf)
      startTimeoutSeconds: 120    # 1..1800
      waitHealthy: true           # optional, default false
```

`waitHealthy: true` wartet nach `start` bis `State.Health.Status == "healthy"`
(Polling, max. `startTimeoutSeconds`). Hat das Image keinen Healthcheck, schlägt die
Prüfung mit klarer Meldung fehl, damit sie nicht still zum No-op wird. Für HTTP-Checks
bleibt `service.wait-http` als nächster Step zuständig.

### Verifikation

| Operation | Vorbedingung | Erfolgskriterium nach Aufruf |
|---|---|---|
| `stop` | Container existiert | `State.Running == false` und `State.Status ∈ {exited, created}`; `Restarting`/`Paused` = Fehler |
| `start` | Container existiert | `State.Running == true`, `State.Restarting == false`; bei `waitHealthy` zusätzlich `healthy` |
| `restart` | Container existiert | beide Kriterien nacheinander |

- Bereits gestoppter Container + `stop` ⇒ Erfolg (idempotent), ebenso `start` bei laufendem.
- `State.Paused == true` ⇒ Fehler (kein implizites `unpause`).
- Nach `stop` wird der Zustand nach 2 s erneut gelesen. Hat eine Restart-Policy
  (`always`) oder ein externer Orchestrator den Container wieder hochgefahren, schlägt
  der Step fehl, statt ein inkonsistentes Backup durchzulassen.

### Fehlercodes (Step-Ebene)

Neu: `container_stop_failed`, `container_start_failed` in `primitives.go`.
Unbekannter Alias und fehlender `control`-Block ergeben `policy_rejected`. Ein nicht
existierender Container ergibt (abweichend vom ersten Entwurf) `container_*_failed`, weil er
am Exit-Code von `docker container inspect` nicht von einem unerreichbaren Docker-Daemon zu
unterscheiden ist. Die Job-`ResultCode`-Allowlist (`src/Core/Job/ResultCode.php`)
**bleibt unverändert**, weil Step-Codes nur in Meldungen/Tails transportiert werden.

### Versionierung & Rollout

- DSL bleibt `version: 1`. Die Erweiterung ist additiv und über **Capabilities**
  abgesichert: Der Agent meldet seine Primitive-Namen im Heartbeat
  (`daemon.sortedNames`), `ActionConfigurator` leitet `required_capabilities` aus
  den Steps ab, und `RepositoryHookConfigurator` lehnt Hooks auf Agents ohne die
  Capability ab (`capability_missing`). Alte Agents erhalten die Action also nie.
- Policy-Kompatibilität: Alte Agents decodieren `containers` strikt und lehnen den
  neuen `control`-Block ab. Reihenfolge: **erst Agent aktualisieren, dann Policy
  erweitern**, im Rollout-Runbook dokumentieren.
- `action-dsl-v1.md` spricht von „seven primitive shapes“ (Task 10B, eingefroren). Die
  Erweiterung ist eine bewusste additive Revision und wird dort so vermerkt (siehe
  offene Frage 1).

## Komponenten

### Agent (Go)

- `agent/internal/primitives/docker_container_control.go` (neu)
  - `type containerControl struct{ docker string; sleep func(time.Duration) }`
  - `Run(ctx, step)`: resolve Container + `control`, inspect, Operation, verify
  - Hilfsfunktionen `inspect`, `stop`, `start`, `waitHealthy` (je ≤ 30 Zeilen)
  - Inspect-Output über `limitedBuffer` (8 KiB), nicht in Job-Tails
- `primitives.go`: Registrierung `"docker.container.control"`, neue Codes
- `sections.go`: `containerEntry.Control *containerControlEntry` + Validierung
  (Timeouts 1..1800, strikt decodiert)
- `action/action.go` `validateStep`: Fall `docker.container.control`
  (`exactFields` primitive/containerAlias/operation, Alias, Operation-Enum)
- Tests: `docker_container_control_test.go` mit Fake-Process-Runner (analog
  `service_control_test.go`): stop/start/restart, idempotent, paused, restarting,
  Auto-Restart nach Stop, Health healthy/unhealthy/kein Healthcheck, Timeout,
  fehlender `control`-Block, unbekannter Alias; `sections_test.go`, `action` Vektoren

### Shared Contract

- `resources/schema/action/v1/action.schema.json`: `$defs.dockerContainerControl` + `oneOf`
- `tests/Fixtures/action-dsl-v1.json`: gültige + negative Fälle (unbekannte Felder,
  Rohname statt Alias, `operation: "kill"`, Timeout im Action-Body), Canonical/Hash-Vektoren
- `examples/actions/`: z. B. `nextcloud-stop.json` / `nextcloud-start.json`
- `examples/policies/`: Container mit `control`-Block

### Services (PHP)

- `Service/Action/ActionDefinitionValidator` — neuer `case 'docker.container.control'`
  (exakte Felder, Alias, Operation-Enum); Tests in den bestehenden Validator-Tests
- `Service/Setup/ActionBuilder`
  - `pre`: bei `runtime.kind = docker` und `stopDuringBackup` ⇒
    `docker.container.control(stop)` auf `appContainer` (nach DB-Dump-Step, damit
    der Dump noch gegen die laufende DB geht, sofern App ≠ DB-Container)
  - `finally`: `docker.container.control(start)` (+ optional `service.wait-http`)
  - `idempotencyClass`: Primitive gilt als **safe** (wie `service.control`)
- `Service/Setup/BlueprintValidator` — Sperre `docker + stopDuringBackup`
  (Zeile 81–83) entfernen; neue Regel: bei Docker + Stop ist `appContainer`
  Pflichtwert
- `Service/Setup/PolicyBuilder` — `control`-Block am App-Container mit Konstanten
  `CONTAINER_STOP_TIMEOUT_SECONDS = 60`, `CONTAINER_START_TIMEOUT_SECONDS = 120`
- `Service/Setup/HostInstructionsBuilder` — Hinweis „Agent ≥ 0.7.0 nötig“ +
  Hinweis zu Restart-Policies (`unless-stopped` ok, `always` nur ohne Daemon-Neustart)
- Wo DB- und App-Container identisch sind: Stop **nach** dem Dump, sonst Abbruch
  in `SetupValuesValidator` mit verständlicher Meldung

### Events / Subscriber

Keine neuen. Ausführung läuft über bestehende Hook-/Job-Pipeline.

### Commands

Keine neuen.

### Administration

- Setup-Wizard (`muwa-agent-setup-builder`, `helper/setup-builder.js`,
  `helper/setup-draft.js`): Checkbox „Container während Backup stoppen“ auch für
  `kind: docker` freischalten; Vorschau zeigt die neuen Steps
- Snippets `de-DE` / `en-GB`: Labels, Hilfetexte (als `<p>`-Hinweis, nicht `help-text`
  im Modal, vgl. 6.7-Bug), Fehlermeldung Capability
- Action-Detail/-Liste: keine Änderung nötig (Capabilities werden serverseitig
  abgeleitet und schon angezeigt)
- Admin-Build nötig (`public/administration/assets` neu bauen)

### Templates (optional)

`nextcloud.json`, `immich.json`, `paperless-ngx.json`: `stopDuringBackup` bleibt
`false` als Default. Der Nutzer schaltet es bewusst im Wizard zu. Der Hinweis zum
Wartungsmodus in `configuration-guide.md` wird auf das neue Primitive umgeschrieben.

## Migrations

Keine. Es gibt keine Schemaänderung: `required_capabilities` und `capabilities` sind
bereits JSON-Listen.

## Konfiguration

- Keine Plugin-Config-Felder.
- Lokale Agent-Policy: neuer optionaler Block `containers.<alias>.control`.
- Versionen: Plugin + Agent **0.7.0**. CHANGELOG und README (Primitive-Tabelle),
  `docs/action-dsl-v1.md`, `docs/configuration-guide.md` (§4 neues Unterkapitel,
  §6 Wartungsmodus, §7 Checkliste), `docs/rollout-runbook.md` (Reihenfolge Agent →
  Policy → Action). Beim Versionssprung `composer.lock` und `plugin:update` in
  `db` und `db_test` aktualisieren.

## Implementierungs-Reihenfolge

1. Shared Contract: Schema + Fixtures (rot)
2. Go: `action.go` Validierung → `sections.go` Policy → Primitive + Tests
3. PHP: `ActionDefinitionValidator` + Tests (Fixture-Vektoren grün in beiden Sprachen)
4. Setup-Wizard Backend (`BlueprintValidator`, `ActionBuilder`, `PolicyBuilder`,
   `HostInstructionsBuilder`) + Tests
5. Administration + Snippets + Build
6. Doku, Beispiele, CHANGELOG, Versionssprung
7. E2E: `agent/packaging/tests/hardening-e2e.sh` um echten Container-Stop/Start
   (z. B. `alpine sleep`) erweitern

## Offene Fragen

1. **DSL-Version:** additiv in `version: 1` mit Capability-Gate (Empfehlung) oder
   formell `version: 2`? V2 würde Envelope, Canonical-Vektoren und Agent-Parser
   verdoppeln, ohne Sicherheitsgewinn, weil die Capability-Prüfung alte Agents
   bereits ausschließt.
2. **Fehlercodes:** eigene `container_*_failed` (Empfehlung, klarer im Log) oder
   `service_*_failed` wiederverwenden?
3. **`waitHealthy`** schon in der ersten Version oder später? Ohne Flag reicht
   `service.wait-http` für Dienste mit HTTP-Endpoint.
4. **Abhängige Container:** Reicht ein Step pro Container (Reihenfolge explizit in
   der Action), oder braucht es Compose-Projekt-Ebene (`docker compose stop`)?
   Empfehlung: pro Container, weil eine Compose-Datei als Pfad/Projekt die Policy-
   Grenze aufweicht.

## Risiken

- **Restart-Policy `always`:** Ein Neustart des Docker-Daemons während des Backups
  startet den Container wieder. Die Nach-Stop-Prüfung erkennt nur sofortiges
  Wiederhochfahren; ein späterer Neustart des Daemons bleibt unbemerkt. Das wird im
  Guide dokumentiert.
- **Downtime bei Fehlern:** Wenn `finally` nicht läuft (Agent-Crash, Deadline), bleibt
  der Container gestoppt. Das Verhalten ist dasselbe wie bei `service.control`. Der
  Journal-/Requeue-Mechanismus für `finally` greift; Monitoring-Hinweis im Runbook.
- **Neu erzeugter Container:** Nach `docker compose up -d` hat der Container eine
  neue ID, aber denselben Namen. Das ist gewollt, weil die Auflösung über den Namen
  läuft. Ein umbenannter Container führt zu `policy_rejected`.
- **Docker-Rechte:** Der Agent braucht bereits Zugriff auf den Docker-Socket. Die neue
  Funktion erweitert die praktische Macht des Agents, deshalb ist der `control`-Block
  Pflicht-Opt-in.
- **Timeouts:** `stopTimeoutSeconds` + Puffer muss in `maxTimeoutSeconds` der Action
  passen (≤ 1800). Der Wizard setzt passende Defaults, bei Handarbeit wird das im
  Guide beschrieben.
