# Host-Systemsicherung in MuckiSafe — Design

Stand: 03.12.2026 · Status: Entwurf zur Freigabe (nach Builder-Check überarbeitet)

## 1. Absicht und Warum

Fast jede MuckiSafe-Instanz soll auch das Host-System sichern, auf dem sie läuft: mindestens
`/etc` und `/var` des Ubuntu-Hosts. Heute geht das nur über die sechs manuellen Schritte in
`docs/host-system-backup/README.md` (abgeleitetes Image mit `setcap`, Compose-Override mit
`cap_add` und Host-Mounts, Repository und Backup-Konfiguration samt Exclude-Liste von Hand in
Facility). Das soll fest eingebaut sein: Der Container bringt die Voraussetzungen von Haus aus
mit, und `MuckiSafeAgentPlugin` bietet eine fertig vorkonfigurierte Systemsicherung, die man nur
noch einschaltet und mit Repository-Pfad, Passwort und Restore-Pfad versieht.

## 2. Ziele, Nicht-Ziele, Anti-Ziele

**Ziele**

- Jede MuckiSafe-Instanz mit dem offiziellen Compose kann den Host lesen und ihre Repositories
  dauerhaft auf dem Host ablegen, ohne Schritt auf dem Server (Entscheidung des Users).
- Ein Schalter schaltet die Systemsicherung ein und aus.
- `/etc` und `/var` werden getrennt gesichert, jeweils in einem eigenen Repository.
- Alle allgemeinen Einstellungen sind vorbelegt (Quellen, Excludes, Zeitplan, Aufbewahrung,
  Hostname). Der User trägt je Sicherung **nur** Repository-Pfad, Passwort und Restore-Pfad ein.
- Statt ein Repository neu anzulegen, kann ein bestehendes restic-Repository übernommen werden.
- Weitere Host-Pfade lassen sich als zusätzliche Sicherungen ergänzen; `/etc` und `/var` sind
  die Vorgaben.

**Nicht-Ziele**

- Kein Restore auf den Host aus der Administration. Restores von Systemdateien laufen weiter als
  root auf dem Host (Besitzer und Rechte bleiben nur so erhalten); der Tab zeigt dafür einen Hinweis.
- Keine automatischen Datenbank-Dumps von Host-Datenbanken (Schritt 5 der Anleitung). Dafür gibt
  es weiterhin Facility-Datenbankverbindungen und Agent-Actions.
- Keine Änderungen am Go-Agenten; macOS bleibt außen vor.
- Keine eigene Backup-Ausführung im Agent-Plugin (siehe Ansätze).

**Anti-Ziele** (würde trotz „funktioniert“ als Fehlschlag gelten)

- Der Container kann den Host verändern. Der Host-Mount ist immer read-only.
- Das Shopware-Recht „Repository anlegen/bearbeiten“ reicht bis zu den Geheimnissen des Hosts.
  Nur Systemsicherungen des Agent-Plugins dürfen Quellen unter `/host` haben (Entscheidung 1b).
- Instanzen mit älterem Compose (ohne `cap_add`) verlieren ihre bestehenden Backups, weil restic
  nicht mehr startet.
- Das Plugin überschreibt Anpassungen, die jemand an den Repositories in Facility vorgenommen hat.
- Passwörter landen in Logs, Messages, API-Antworten oder Prozess-Argumenten.

## 3. Rahmenbedingungen

- Der Shopware-Plugin-Code läuft **im** Container und kann Mounts und Capabilities nicht selbst
  setzen. Diese gehören in `muckiware/MuckiSafe` (`docker/Dockerfile`, `docker-compose.yml`).
- `scheduler` läuft direkt als `www-data` (`user: www-data` im Compose), `app` startet als root und
  wechselt erst später. Eine Capability kann also nicht zur Laufzeit per `setcap` gesetzt werden.
- Eine Datei-Capability mit Effective-Bit auf einem Binary, dessen Capability nicht im
  Bounding-Set liegt, lässt `execve` scheitern. `setcap` direkt auf `/usr/bin/restic` würde alle
  Backups jeder Instanz ohne `cap_add` lahmlegen.
- `no-new-privileges` verwirft Datei-Capabilities (restic startet dann, kann aber nicht alles lesen).
- Docker Engine ≥ 25 macht `:ro`-Bind-Mounts rekursiv read-only (auch Unter-Mounts wie weitere
  Platten). Darunter sind Unter-Mounts nur so geschützt wie ihre Dateirechte.
- Facility kann Exclude-Muster erst ab der Version mit `exclude_patterns` (Branch
  `feat/backup-exclude-patterns`, Release geplant als `0.12.0`; nutzt `muckiware/restic ^1.7`).
- Facility sperrt den Repository-Pfad nach dem Anlegen; `repository_password`/`password_source`
  und die Hook-Felder sind `WriteProtected(SYSTEM_SCOPE)`.
- In `MuckiFacilityPlugin` und `MuckiSafeAgentPlugin` committet der User selbst.
- Shopware 6.6 und 6.7 müssen beide funktionieren (Agent-Plugin: `~6.6.10.14 || ~6.7.6`).

## 4. Ansätze

| | Ansatz | Bewertung |
|---|---|---|
| **A** | **Das Agent-Plugin steuert normale Facility-Repositories.** Ein Tab „Systemsicherung“ legt über Facility-Services echte Facility-Repositories an (neu oder Übernahme), belegt sie vor und merkt sich, welche ihm gehören. Der Schalter aktiviert bzw. deaktiviert Repositories und Zeitpläne. | Nutzt Backup, Zeitplan, Snapshots, Restore, S3-Spiegel und Übernahme von Facility vollständig. Nachteil: Die Repositories sind in Facility sichtbar und änderbar, das Plugin muss mit Abweichungen umgehen. **Vom User gewählt.** |
| B | Eigene Backup-Ausführung im Agent-Plugin (eigene Entity, eigener Zeitplan, restic direkt). | Baut Zeitplan, Snapshots, Restore und Spiegel doppelt und widerspricht „Facility ist das Backup-Plugin“. Verworfen. |
| C | Nur Vorbelegung bei der Installation (inaktive Facility-Repositories, Rest in Facility ausfüllen). | Scheitert an Facility: Repository-Pfad ist Pflicht beim Anlegen und danach gesperrt; Übernahme ist ein eigener Weg. Verworfen. |

Für den Container-Teil gab es eine eigene Abwägung:

| | Capability-Weg | Bewertung |
|---|---|---|
| **1** | **`/usr/bin/restic` wird ein Startskript**, das am Bounding-Set erkennt, ob `DAC_READ_SEARCH` verfügbar ist, und dann eine Kopie mit Datei-Capability oder die normale Kopie startet. | Alte Composes laufen unverändert weiter; Facility muss nichts wissen. **Gewählt (Vorschlag, vom User nicht beanstandet).** |
| 2 | `setcap` direkt auf `/usr/bin/restic`. | Bricht alle Instanzen ohne `cap_add`. Verworfen (Anti-Ziel). |
| 3 | Separates Binary `restic-host` und Binary-Pfad pro Repository in Facility. | Braucht neues Facility-Feld und Sonderlogik an jeder restic-Stelle. Verworfen. |

Mount-Umfang: Der User hat entschieden, das **ganze Host-Dateisystem** read-only unter `/host`
einzuhängen (statt nur `/etc` und `/var`), damit weitere Host-Pfade ohne Serverschritt funktionieren.

## 5. Entschiedene Teile des Wie

### 5.1 Container (`muckiware/MuckiSafe`)

**`docker-compose.yml`, Services `app` und `scheduler`:**

- Volume: Host `/` read-only nach `/host`. Long Syntax mit `read_only: true`; wenn die
  unterstützte Compose-Version es kann, zusätzlich `bind: { recursive: readonly }`.
- `cap_add: [DAC_READ_SEARCH]`.
- Repository- und Restore-Mounts fest im offiziellen Compose (Entscheidung 2):
  `${BACKUP_REPOS_PATH:-./backup-repos}:/var/backups/muckisafe` und
  `${RESTORE_REPOS_PATH:-./backup-repos}:/var/restores/muckisafe`. `docker-compose.override.yml`
  wird dafür überflüssig; die README beschreibt, dass ein vorhandenes Override mit denselben
  Zielen weiter funktioniert (Compose verschmilzt Volumes über das Ziel im Container) und entfernt
  werden kann.
- Kein `security_opt: no-new-privileges` auf diesen Services.
- Kommentar im Compose: was der Mount freigibt, Docker ≥ 25 empfohlen, wie man es abschaltet.

**`docker/Dockerfile`:**

- `libcap2-bin` installieren.
- Das heruntergeladene restic-Binary nach `/usr/lib/muckisafe/restic` legen und eine Kopie
  `/usr/lib/muckisafe/restic-host` mit `setcap cap_dac_read_search=+ep` anlegen (`getcap` im Build
  prüfen).
- `/usr/bin/restic` wird ein kleines Shell-Skript: liest `CapBnd` aus `/proc/self/status`; ist Bit 2
  (`CAP_DAC_READ_SEARCH`) gesetzt, `exec /usr/lib/muckisafe/restic-host "$@"`, sonst
  `exec /usr/lib/muckisafe/restic "$@"`. Ausgabe, Exit-Codes und Argumente bleiben unverändert
  (`restic version` etc. funktionieren wie bisher).

**Doku:** `docs/host-system-backup/README.md` im MuckiSafe-Repo wird auf den neuen Stand
gekürzt (keine Override-/Image-Schritte mehr; Einrichtung im Tab; Restore auf dem Host; Abschalten
der Freigabe durch Entfernen von Mount und `cap_add` per Override). Die Kopie im Agent-Plugin
(`docs/host-system-backup/README.md`) wird entsprechend ersetzt.

### 5.2 Facility (`muckiware/facility-plugin`)

- Release der Exclude-Muster (bereits umgesetzt, Branch `feat/backup-exclude-patterns`) als
  `0.12.0`. Keine weiteren Facility-Änderungen nötig; die `/host`-Sperre liegt im Agent-Plugin
  (5.3, „Host-Quellen-Sperre“).

### 5.3 Agent-Plugin (`muckiware/mucki-safe-agent-plugin`)

**Abhängigkeit:** `muckiware/facility-plugin: ^0.12`; `FacilityDependencyGuard` prüft dieselbe
Mindestversion. Plugin-Version `0.5.0`.

**Sicherungen („Sets“):** Eine Sicherung ist genau ein Facility-Repository mit genau einem
Host-Quellpfad. Feste Sets `etc` (Quelle `/host/etc`) und `var` (Quelle `/host/var`); weitere Sets
mit frei gewähltem Host-Pfad (Eingabe `/opt/foo` → Quelle `/host/opt/foo`).

**Neue Tabelle** `muwa_agent_system_backup` (eigene Migration, DAL-Definition, beim Uninstall ohne
`keepUserData` gedroppt wie die übrigen Agent-Tabellen):

| Feld | Bedeutung |
|---|---|
| `id` | Primärschlüssel |
| `set_key` | `etc`, `var` oder `custom` |
| `host_path` | Host-Pfad, z. B. `/etc`, `/opt/foo` (eindeutig) |
| `backup_repository_id` | FK auf `muwa_backup_repository`, `ON DELETE SET NULL` |
| `provisioned` | `true` = vom Plugin angelegt/übernommen und vorbelegt, `false` = nur verknüpft |
| `saved_active` | Zustand von `active` beim Ausschalten (NULL solange der Schalter an ist) |
| `saved_schedule_enabled` | Zustand des Zeitplans beim Ausschalten (NULL solange an) |
| `created_at` / `updated_at` | |

Der globale Schalter liegt in der Plugin-Konfiguration (`MuckiSafeAgentPlugin.config.systemBackupEnabled`,
Default aus).

**Vorgaben beim Anlegen** (Konstanten im Code, z. B. `Core\SystemBackupDefaults`):

| Einstellung | `etc` | `var` | weitere |
|---|---|---|---|
| Name | `Host /etc` | `Host /var` | `Host <pfad>` |
| Quelle | `/host/etc` | `/host/var` | `/host<pfad>` |
| Excludes | keine | Liste unten | keine |
| Zeitplan | `30 2 * * *` | `0 3 * * *` | `30 3 * * *` |
| Aufbewahrung | 7 täglich, 4 wöchentlich, 6 monatlich, 0 jährlich | gleich | gleich |
| Hostname | Inhalt von `/host/etc/hostname` (getrimmt), sonst leer | gleich | gleich |
| Typ | `noneDatabase` (nur Dateien) | gleich | gleich |

Excludes für `var`: `/host/var/lib/docker`, `/host/var/lib/containerd`, `/host/var/lib/lxcfs`,
`/host/var/lib/snapd/snaps`, `/host/var/snap`, `/host/var/cache`, `/host/var/tmp`, `/host/var/crash`,
`/host/var/lib/apt/lists`, `/host/var/lib/mucki-agent/wakeup`, `/host/var/lib/mysql`,
`/host/var/lib/postgresql`. Dazu kommen die Host-Quellen der Mounts von `/var/backups/muckisafe`
und `/var/restores/muckisafe`, abgeleitet aus `/proc/self/mountinfo` (Feld *root* des Bind-Mounts,
mit Präfix `/host`), wenn sie unter `/var` liegen. Lässt sich die Quelle nicht bestimmen, bleibt
`/host/var/backups/muckisafe` als fester Fallback. *(Festlegung nach Builder-Check.)*

Die Vorgaben werden **nur beim Anlegen bzw. Übernehmen** geschrieben. Danach ist Facility der Ort
für Feinanpassungen (Excludes, Zeitplan, Aufbewahrung); das Plugin überschreibt sie nie.

**Anlegen einer Sicherung** (Service im Agent-Plugin, z. B. `Service\SystemBackup\SystemBackupProvisioner`):

1. Eingaben prüfen: Repository-Pfad, Passwort (mit Wiederholung bei „neu“), Restore-Pfad; Host-Pfad
   absolut, ohne `..`, nicht `/`, nicht schon als Set vorhanden. Repository- und Restore-Pfad
   dürfen nicht unter `/host` liegen. Vorschlag im Formular:
   `/var/backups/muckisafe/host-<name>` bzw. `/var/restores/muckisafe/host-<name>`; liegt der Pfad
   nicht auf einem Mount (nur Container-Dateisystem), zeigt der Tab eine Warnung.
2. „Neu anlegen“: Facility `BackupRepository::initRepository()` (restic init), danach
   `createBackupRepository()` mit Passwortquelle `encrypted`.
   „Übernehmen“: Facility `RepositoryTakeover::takeover()` mit Pfad, Passwort, Restore-Pfad.
3. Vorgaben per DAL-Update im System-Scope setzen (nur nicht schreibgeschützte Felder: Name,
   `backupPaths`, `excludePatterns`, Forget-Werte, Hostname, `active`, Typ).
4. Zeitplan über Facility `ScheduleConfiguration::configure()`; aktiv genau dann, wenn der
   globale Schalter an ist.
5. Eintrag in `muwa_agent_system_backup` schreiben (`provisioned = true`).

**Verknüpfen** (dritter Weg, für Instanzen mit der alten manuellen Anleitung): ein vorhandenes
Facility-Repository auswählen und der Sicherung zuordnen (`provisioned = false`). Es werden
**keine** Vorgaben geschrieben, weder Excludes noch Zeitplan, Aufbewahrung oder Name. Die
Host-Quellen-Sperre erlaubt danach `/host`-Pfade in diesem Repository. Alte Quellen wie
`/host/etc` aus den Einzel-Mounts der alten Anleitung bleiben gültig, weil der neue `/`-Mount
dieselben Pfade liefert. *(Festlegung nach Builder-Check.)*

Schlägt Schritt 2 fehl, wird nichts gespeichert und die Facility-Fehlermeldung angezeigt (bei
Übernahme die `MUWA_TAKEOVER_*`-Codes). Schlägt ein späterer Schritt fehl, bleibt das
Facility-Repository bestehen und der Tab zeigt die Sicherung als „unvollständig eingerichtet“ mit
der Möglichkeit, die Vorgaben erneut anzuwenden.

**Schalter:** Aus → für jede verknüpfte Sicherung den aktuellen Zustand von `active` und Zeitplan
in `saved_active`/`saved_schedule_enabled` merken, dann beides abschalten. An → genau den
gemerkten Zustand wiederherstellen (eine in Facility bewusst deaktivierte Sicherung bleibt aus);
neu eingerichtete Sicherungen starten aktiv. Beim Umschalten des Zeitplans liest das Plugin Cron
und Zeitzone aus Facility und gibt sie unverändert an `ScheduleConfiguration::configure()` zurück.
Repositories, Snapshots und Daten bleiben erhalten. *(Festlegung nach Builder-Check.)*
Einschalten ist nur möglich, wenn die Statusprüfung `/host` als eingehängt erkennt.

**Abweichungen:** Wurde das Facility-Repository gelöscht (`backup_repository_id` NULL), zeigt der
Tab die Sicherung als „Repository fehlt“ und bietet erneut „neu anlegen / übernehmen“ an. Eine
Sicherung kann „gelöst“ werden (Eintrag löschen, Facility-Repository bleibt als normales Repository
bestehen). Ein Wechsel des Repository-Pfads geht nur über Lösen und neu Einrichten.

**Host-Quellen-Sperre** (Entscheidung 1b): Ein Subscriber im Agent-Plugin (Muster wie
`AgentEntityWriteGuardSubscriber`, auf die DAL-Schreibvalidierung von `muwa_backup_repository`)
weist jedes Schreiben ab, bei dem ein Eintrag in `backupPaths` gleich `/host` ist oder darunter
liegt (Pfad normalisiert, ohne `..`-Tricks), sofern das Repository nicht in
`muwa_agent_system_backup` verknüpft ist. Das gilt auch im System-Scope, also für Anlegen über
Facility-Controller und Übernahme. Der Provisioner setzt für seine eigenen Schreibvorgänge eine
Context-Markierung, die die Sperre passieren lässt (die Verknüpfung entsteht erst danach).
Fehlercode z. B. `MUWA_AGENT_HOST_SOURCE_FORBIDDEN` mit verständlicher Meldung in der
Facility-Administration. Restliches Risiko, dokumentiert: Wer root im Container ist (SSH-Zugang),
kann den Host lesen.

**Statusprüfung** (Admin-Route, z. B. `GET /api/_action/muwa-agent/system-backup/status`):

- `/host` eingehängt: `/host/etc/os-release` lesbar.
- Capability im Bounding-Set: Bit 2 von `CapBnd` in `/proc/self/status`.
- `NoNewPrivs` = 0.
- Repository-Mount vorhanden: `/var/backups/muckisafe` ist ein eigener Mount (`mountinfo`).
- Auf Knopfdruck (`POST .../system-backup/probe`): Probesicherung von `/host/etc` in ein
  temporäres Repository unter dem System-Temp-Verzeichnis über `muckiware/restic`, Ergebnis
  „vollständig lesbar“ (Exit 0) oder „Dateien nicht lesbar“ (Exit 3), danach Aufräumen.
  Läuft als `www-data` im `app`-Container, also wie echte manuelle Läufe.

**Administration:** neuer Tab „Systemsicherung“ im Modul `muwa-agent` (eigene Route
`muwa.agent.index.system-backup`, Eintrag im Mucki-Agent-Hauptmenü und auf der Übersichtsseite).
Inhalt:

```
Systemsicherung                                      [ Schalter: Aus/An ]
Status: /host eingehängt ✓  Capability ✓  [Leserechte prüfen]

┌ /etc ──────────────────────────────────────────────────────────────┐
│ ( ) Neu anlegen  ( ) restic-Repository übernehmen  ( ) verknüpfen    │
│ Repository-Pfad [__________]  Passwort [____] (Wiederholen [____])   │
│ Restore-Pfad    [__________]                     [Einrichten]        │
│ — oder, wenn eingerichtet —                                          │
│ Repository „Host /etc“ → Link zu Facility · letzter Lauf · [Lösen]   │
└──────────────────────────────────────────────────────────────────────┘
┌ /var ─ (wie oben) ───────────────────────────────────────────────────┐
[+ Weiteren Host-Pfad hinzufügen]
Hinweis: Wiederherstellen von Systemdateien als root auf dem Host (Link Doku)
```

Pfadfelder nutzen, wenn praktikabel, den Ordner-Browser von Facility
(`muwa-backup-repository-path-field`); sonst einfache Textfelder.

**Rechte:** Anzeigen mit `muwa_agent.viewer`. Einrichten, Lösen, Schalten und Probe mit einem
neuen Recht `muwa_agent.system_backup` (Gruppe „additional_permissions“ wie `muwa_agent.provision`);
die Route prüft zusätzlich `muwa_backup_repository:create` bzw. `:update`.

**Snippets** de-DE und en-GB; Plugin-README, CHANGELOG und `docs/` werden ergänzt.

## 6. Reihenfolge der Auslieferung

1. Facility `0.12.0` (Excludes) veröffentlichen.
2. MuckiSafe-Image und Compose (Startskript, Capability, `/host`-Mount). Unabhängig vom Plugin
   nutzbar, ändert für bestehende Backups nichts.
3. Agent-Plugin `0.5.0` mit Tab, Tabelle, Routes; danach MuckiSafe-Image mit der neuen Plugin-Version.

## 7. Dem Builder überlassen

- Genaue Klassen- und Routennamen, Aufteilung der Vue-Komponenten.
- Ob die Statusprüfung beim Öffnen des Tabs automatisch läuft (die Probe nur auf Knopfdruck).
- Ob `bind: { recursive: readonly }` mit der Ziel-Compose-Version nutzbar ist.
- Formulierung der Hinweise und Snippets.
- Tests: Unit-Tests für Vorgaben und Provisioner (Facility-Services gemockt), Integrationstest für
  Migration und Routes, Administration-Tests im Stil der vorhandenen, Shell-Test für das
  restic-Startskript (mit und ohne Capability).
