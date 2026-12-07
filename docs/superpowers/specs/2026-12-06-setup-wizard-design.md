# Einrichtungsassistent für Agent-Actions und Policies — Design

Stand: 06.12.2026 · Status: Entwurf zur Freigabe (nach Builder-Check überarbeitet)

## 1. Absicht und Warum

Damit der MuckiSafe-Agent einen Dienst (Nextcloud, Immich, …) vor einem Backup vorbereiten kann,
braucht es heute zwei Dinge, die man von Hand schreibt: eine **Policy-Datei** auf dem Host
(`/etc/mucki-agent/policies/*.yaml`, Aliase → konkrete Pfade, Container, Kommandos, URLs) und eine
oder mehrere **Actions** in der Administration (DSL v1, Schritte, die nur Aliase referenzieren).
Wie beides zusammenpasst, erklärt `docs/configuration-guide.md` auf rund 1000 Zeilen.

Ein Einrichtungsassistent im Admin soll Schritt für Schritt durch die Konfiguration eines Dienstes
führen. Ergebnis: die passenden Actions sind gespeichert (optional mit Hooks), und eine fertige
Policy-YAML steht zum Download bereit, die der Host-Admin nach `/etc/mucki-agent/policies/`
kopiert. Niemand soll die Dokumentation erst durcharbeiten müssen.

Wer den Assistenten bedient, hat oft keinen Root-Zugang zum Host. Der Assistent sammelt alles
Host-Spezifische an einer Stelle und gibt das, was auf dem Host zu tun ist, als Datei plus
kopierfertige Befehle zum Weiterreichen aus.

## 2. Ziele, Nicht-Ziele, Anti-Ziele

**Ziele**

- Assistent mit festem Ablauf: Vorlage wählen → Host-Werte → Optionen → Ergebnis → (optional) Hooks.
- Mitgelieferte Vorlagen: Nextcloud, Immich, Paperless-ngx, Bitwarden, Jellyfin und
  „Datenbank-Container + Verzeichnisse“ (MariaDB/MySQL oder PostgreSQL, beliebige Ordner).
- **Nutzer erstellen eigene Vorlagen** für unbekannte Dienste über einen geführten Baukasten,
  ohne die Primitives kennen zu müssen. (Entscheidung des Users: der Nutzer selbst, nicht nur
  Experten; ein Admin kommt mit demselben Werkzeug klar.)
- Der Assistent legt **alle nötigen Actions** an (`pre`, ggf. `post`, ggf. `finally`) und bietet
  am Ende **optional** an, sie als Hooks an ein Facility-Repository und einen Agent zu binden.
  (Entscheidung des Users)
- Die Eingaben werden als **Einrichtung** gespeichert; eine Einrichtung lässt sich erneut öffnen,
  ändern und erzeugt dann eine neue YAML und aktualisiert ihre Actions/Hooks. (Entscheidung des Users)
- Ergebnis-Seite mit Download der YAML und den nötigen Host-Befehlen zum Kopieren.
- Vorlagen lassen sich als JSON exportieren und importieren (Weitergabe zwischen Instanzen).

**Nicht-Ziele**

- Keine automatische Übertragung der Policy auf den Host (siehe Ansätze, C).
- Keine Änderungen am Go-Agenten und an der Action-DSL v1. Der Assistent erzeugt nur, was V1 kann.
- Keine Facility-Repositories oder -Quellen anlegen. Der Assistent **erinnert** nur daran, welche
  Host-Verzeichnisse Quellen des Repositorys sein müssen.
- Kein freier Primitive-Editor im Baukasten. Wer Schritte einzeln zusammenstellen will, nutzt
  weiterhin die bestehende Action-Detailseite.
- Bestehende, von Hand angelegte Actions werden nicht in Einrichtungen umgewandelt.

**Anti-Ziele** (wäre trotz „funktioniert“ ein Fehlschlag)

- Passwörter oder andere Geheimnisse werden abgefragt, gespeichert oder landen in YAML/`argv`.
- Eine erzeugte YAML wird vom Agent abgelehnt (`config validate` schlägt fehl) oder kollidiert
  mit Aliasen anderer Dateien. Ein Fehler in einer Datei legt die **ganze** Policy lahm.
- Der Assistent täuscht Konsistenz vor, die V1 nicht liefern kann (z. B. SQLite in einem
  Docker-Container, der nicht gestoppt werden kann).
- Der Assistent überschreibt oder löscht Actions/Hooks, die nicht zu seiner Einrichtung gehören.

## 3. Rahmenbedingungen (aus dem Bestand)

- **DSL v1**: sieben Primitives (`service.control`, `service.wait-http`, `docker.container.exec`,
  `file.write-pipeline`, `file.retention`, `filesystem.acl.read`, `filesystem.assert-readable`).
  Einen Docker-Container stoppen kann keine davon.
- **Policy-Regeln** (Go: `agent/internal/policy/policy.go`, beschrieben in
  `docs/configuration-guide.md` §3): Alias-Regex `^[a-z][a-z0-9]*(-[a-z0-9]+)*$`, ≤ 64 Zeichen;
  unbekannte Keys sind Fehler; **ein Alias darf über alle Dateien nur einmal vorkommen**;
  Shells/Interpreter als Programm in `argv` verboten; Container-Name nicht rein hexadezimal;
  Pfade absolut, sauber, nicht `/`; Destination-`suffix` endet auf `.gz`, `mode` ≤ `0644`;
  Endpoint braucht `allowedIpRanges` in kanonischer CIDR-Form; Redirects nur über `locations`.
- **`install.sh` legt `policy.yaml` nur mit `version: 1` an.** Einen Principal
  `muckisafe-backup` gibt es auf einem frischen Host nicht.
- Neue `paths`/`destinations` erfordern `sudo ./install.sh` (systemd-Sandbox), sonst genügt
  `systemctl reload mucki-agent`.
- **Actions** werden ausschließlich über `ActionConfigurator::save(ActionDraft)` geschrieben;
  `technicalName` ist unveränderlich, ein Update mit gleicher `id` ersetzt die Definition.
- **Hooks** werden ausschließlich über `RepositoryHookConfigurator` geschrieben; ein Hook pro
  Repository und Phase; Repositories mit Legacy-Kommandos können keine Hooks bekommen.
- Der Pfad-Browser `muwa-agent-host-path-field` listet Host-Verzeichnisse über den read-only
  Host-Mount des MuckiSafe-Containers (Route der Systemsicherung, ACL `muwa_agent.system_backup`).
- Bekannter 6.7-Fehler: `:help-text` in `sw-modal` bricht das Rendern → Assistent als eigene
  Seite, nicht als Modal.

## 4. Ansätze

| | Ansatz | Bewertung |
|---|---|---|
| **A** | **Generator serverseitig in PHP**: Entities für Vorlagen und Einrichtungen, ein Service erzeugt Policy-Array → YAML (`symfony/yaml`) und Action-Definitionen; Actions über `ActionConfigurator`, Hooks über `RepositoryHookConfigurator`; Admin ist reine Oberfläche. | **Gewählt (User).** Eine Quelle der Wahrheit, mit PHPUnit testbar, erneutes Öffnen nutzt denselben Service. Policy-Regeln des Go-Agents müssen in PHP nachgebildet werden; ein Kreuztest gegen den Go-Validator hält beide synchron. |
| B | Generator im Admin-JavaScript, Download per Blob, Server speichert nur. | Schneller gebaut, aber die Logik für Root-Konfiguration läge in Vue-Komponenten, schwer testbar. |
| C | Agent holt die Policy selbst vom Server. | Verworfen: hebt die Sicherheitsgrenze auf (Policy gehört root; Admin-Nutzer können nur kombinieren, was root freigibt). |

## 5. Design

### 5.1 Begriffe

- **Vorlage** (`muwa_agent_setup_template`): beschreibt die *Struktur* eines Dienstes, ohne
  Host-Werte. Mitgelieferte Vorlagen sind schreibgeschützt (`builtIn = true`), lassen sich aber
  duplizieren.
- **Einrichtung** (`muwa_agent_setup`): eine konkrete Anwendung einer Vorlage auf einen Host:
  Kürzel, Host-Werte, Optionen, erzeugte Actions und Hooks.

### 5.2 Vorlagen-Struktur (Blueprint)

Eine Vorlage ist ein JSON-Dokument mit `version: 1` und festen Bausteinen. Die mitgelieferten
Dienste sind fertig ausgefüllte Blueprints in genau diesem Format. Es gibt eine Generator-Logik,
keine Sonderfälle pro Dienst.

| Baustein | Inhalt | erzeugt |
|---|---|---|
| `runtime` | `docker` oder `systemd`; bei `systemd`: `stopDuringBackup` (bool), Vorgabe Unit-Name | `services`, `service.control stop` (pre) und `start` (finally) |
| `database` | `none`, `mariadb`, `postgresql`; Vorgaben für DB-Name/User; `dumpLocation`: eigener Ordner oder Unterordner eines Ordners (Immich: `backups` unter „Upload“) | `containers`, `commands` (Standard-`argv` je Engine), `paths`, `destinations`, `checks` (Destination-Check), `file.write-pipeline`, `file.retention`, `filesystem.assert-readable` |
| `containerCommand` | optional, wie Bitwarden: `argv` (in der Vorlage fest), Container-Rolle, Timeout, erwartete Ausgabedatei (`directory` relativ zu einem Ordner, `suffix`) | `commands`, `docker.container.exec`, `match`-Check |
| `folders[]` | je Ordner: Schlüssel, Bezeichnung, `recursive`, `grantRead` (ACL setzen ja/nein; Paperless: nein), `requiredRelativePaths[]` (optional), `largeTree` (Hinweis `maxEntries` zählen) | `paths`, `checks`, `filesystem.acl.read`, `filesystem.assert-readable` |
| `healthCheck` | optional: Phase (`post` oder nach dem Start in `finally`), Vorgabe-Pfad (z. B. `/status.php`), erwartete Status, optionale `locations`, `jsonFields` | `endpoints`, `service.wait-http` |

Regeln, die der Baukasten durchsetzt:

- `database = sqlite` gibt es nicht als Engine. Fragt der Baukasten „Datenbank?“ und der Nutzer
  wählt SQLite, gilt: nur mit `runtime = systemd` und `stopDuringBackup = true` (die Datei liegt
  dann in einem Ordner). Bei Docker zeigt der Baukasten einen Hinweis, dass V1 das nicht konsistent
  sichern kann (Anti-Ziel), und erlaubt keine Fertigstellung mit dieser Kombination.
- `containerCommand.argv` wird gegen dieselben Regeln wie die Policy geprüft (Shell-Blacklist,
  1–64 Einträge, erstes nicht mit `-`).
- Eine Vorlage braucht mindestens einen Baustein, der etwas tut (Datenbank, Kommando, Ordner oder
  Dienst stoppen).

Standard-`argv` je Engine (Container-Authentifizierung, nie Passwörter):

- MariaDB/MySQL: `mariadb-dump --defaults-extra-file=/etc/mysql/backup.cnf --single-transaction
  --quick --routines --triggers --events --default-character-set=utf8mb4 --databases <db>`
  (Option „MySQL“ nutzt `mysqldump` mit denselben Argumenten).
- PostgreSQL: `pg_dump --clean --if-exists --dbname=<db> --username=<user>`.

Die Datei `backup.cnf` fragt der Assistent nicht ab. Er gibt die Befehle zum Anlegen und Mounten
mit einem Platzhalter für das Passwort aus (§5.6).

### 5.3 Aliase

Jede Einrichtung hat ein **Kürzel** (z. B. `nextcloud`, `cloud2`), Alias-Regex-konform, ≤ 40
Zeichen, eindeutig über alle Einrichtungen. Alle Aliase der Einrichtung sind `<kürzel>-<rolle>`
(`nextcloud-db`, `nextcloud-dumps`, `nextcloud-data-readable`, …). Der Nutzer sieht Aliase nur in
der Vorschau. Zwei Instanzen desselben Dienstes auf einem Host unterscheiden sich durch das Kürzel.

**Principal:** Jede erzeugte Datei definiert einen eigenen Principal `<kürzel>-reader` (UID/GID 33,
Vorgabe, im Assistenten änderbar). *Meine Entscheidung:* Der Agent verbietet doppelte Aliase über
Dateien, und `policy.yaml` enthält auf frischen Hosts keinen Principal. Ein eigener Principal je
Datei macht jede Datei in sich vollständig und kollisionsfrei.

Dateiname auf dem Host: `<kürzel>.yaml`. Actions: technischer Name `setup-<kürzel>-<phase>`, bei
Kollision mit einer bestehenden (z. B. deaktivierten, abgelösten) Action `setup-<kürzel>-<phase>-<n>`
mit dem nächsten freien Zähler; Label `<Einrichtungsname> (<Phase>)`. *Meine Entscheidung:*
technische Namen sind eindeutig und unveränderlich, und Actions lassen sich nicht löschen (§5.8).
Ein Kürzel ist eindeutig über die *bestehenden* Einrichtungen; nach dem Löschen einer Einrichtung
darf es wiederverwendet werden.

**Kollisionen mit handgeschriebenen Dateien** (z. B. eine bestehende `nextcloud.yaml` mit Alias
`nextcloud-db`) kann der Server nicht sehen. Der Host-Befehlsblock enthält deshalb
`mucki-agent config validate` vor `install.sh`/`reload`, und die Ergebnis-Seite nennt den
typischen Fehler „alias defined twice“ samt Abhilfe (anderes Kürzel).

### 5.4 Einrichtung (Daten)

`muwa_agent_setup`:

| Feld | Inhalt |
|---|---|
| `id`, `name`, `shortName` (Kürzel, unveränderlich nach dem ersten Speichern) | |
| `templateId` (nullable, Vorlage kann gelöscht werden) | Herkunft |
| `blueprint` (JSON) | **Kopie** der Vorlagen-Struktur zum Zeitpunkt der Einrichtung. *Meine Entscheidung:* spätere Vorlagen-Änderungen ändern bestehende Einrichtungen nicht stillschweigend. Die Einrichtung darf ihre Kopie nur in einem Punkt ändern: Ordner hinzufügen/entfernen, wenn die Vorlage `folders` als `extendable` markiert (so bei „Datenbank-Container + Verzeichnisse“). Alle anderen Strukturänderungen laufen über den Baukasten (neue/duplizierte Vorlage). Geprüft wird die geänderte Kopie mit `BlueprintValidator`, die Werte mit `SetupValuesValidator`. |
| `values` (JSON) | Host-Werte (Container-Namen, Pfade, Unit, URL, IP-Bereich, DB-Name/User, Principal-UID/GID) |
| `options` (JSON) | Aufbewahrung (`keep`/`maximumKeep`), Timeouts, `maximumBytes`, `maxEntries` je Ordner, Fail-on-error |
| `actionIds` (JSON: Phase → Action-ID) | erzeugte Actions |
| `hookIds` (JSON: Phase → Hook-ID), `facilityRepositoryId`, `agentHostId` (nullable) | erzeugte Hooks |
| `policyHash` | SHA-256 der zuletzt erzeugten YAML, für den Hinweis „Host-Datei veraltet“ |
| `createdAt`, `updatedAt` | |

`muwa_agent_setup_template`: `id`, `technicalName`, `label`, `description`, `builtIn`,
`blueprint` (JSON), `createdAt`, `updatedAt`. Mitgelieferte Vorlagen kommen per Migration und
werden bei Plugin-Updates per Migration aktualisiert (nur `builtIn`-Zeilen).

Beide Entities werden wie Actions nur über eigene Admin-Routen geschrieben, nicht über die
generische DAL-API (lesen über DAL ist ok).

### 5.5 Generator (PHP)

Namespace `MuckiSafeAgentPlugin\Service\Setup`:

- `BlueprintValidator`: prüft Vorlagen (Struktur, Regeln aus §5.2), auch beim Import.
- `SetupValuesValidator`: prüft Host-Werte gegen die Policy-Regeln (Pfade, Container-Name,
  Unit-Name `*.service`, URL ohne Credentials/Fragment, kanonische CIDR, IDs ≠ 0, Limits).
- `PolicyBuilder`: Blueprint + Werte + Optionen → Policy-Array (§5.3-Aliase).
- `PolicyYamlRenderer`: Policy-Array → YAML mit Kopfkommentar (erzeugt von MuckiSafe,
  Einrichtungsname, Datum, „nicht von Hand ändern, sondern Einrichtung im Admin öffnen“, kurzer
  Host-Befehlsblock als Kommentar, damit die Datei allein reicht).
- `ActionBuilder`: Blueprint → Action-Definitionen je Phase in der empfohlenen Reihenfolge
  (`configuration-guide.md` §4.9: stoppen → Dump → Retention → ACL je Ordner → Checks je Ordner →
  Dump-Check; post: Health-Check; finally: starten → Health-Check). Idempotenzklasse:
  `non_retryable`, sobald `file.write-pipeline`, `docker.container.exec` oder `file.retention`
  enthalten ist, sonst `safe`. Timeouts aus den Optionen (Vorgabe: Default 600, Maximum 1800).
- `HostInstructionsBuilder`: liefert die Host-Befehle (§5.6) als strukturierte Liste.
- `SetupConfigurator`: speichert/aktualisiert eine Einrichtung transaktional (§5.8).

### 5.6 Ergebnis und Host-Befehle

Die Ergebnis-Seite zeigt: Vorschau der YAML, Button **YAML herunterladen**, die Liste der
gespeicherten Actions, und einen Befehlsblock zum Kopieren, z. B. für Nextcloud:

```bash
# 1. Dump-Verzeichnis anlegen
sudo install -d -o 33 -g 33 -m 0750 /srv/nextcloud/db-dumps
# 2. (MariaDB) Zugangsdatei anlegen und read-only in den DB-Container mounten
sudo install -d -m 0750 /srv/nextcloud/secrets
sudo tee /srv/nextcloud/secrets/backup.cnf >/dev/null <<'EOF'
[client]
user=nextcloud
password=<PASSWORT EINTRAGEN>
EOF
sudo chmod 0600 /srv/nextcloud/secrets/backup.cnf
#    docker-compose.yml, Dienst der Datenbank:  - /srv/nextcloud/secrets/backup.cnf:/etc/mysql/backup.cnf:ro
# 3. Große Ordner zählen und ggf. maxEntries im Assistenten anpassen
sudo find /srv/nextcloud/data | wc -l
# 4. Policy installieren
sudo install -o root -g root -m 0644 nextcloud.yaml /etc/mucki-agent/policies/nextcloud.yaml
sudo mucki-agent config validate --config /etc/mucki-agent/config.yaml
sudo ./install.sh        # bei neuen/geänderten Pfaden; sonst: sudo systemctl reload mucki-agent
```

Darunter eine Erinnerung: Diese Host-Verzeichnisse müssen Quellen des Facility-Repositorys sein und
im MuckiSafe-Container erreichbar (Liste der Ordner und des Dump-Verzeichnisses).

Download: `GET /api/_action/muwa/agent/setup/{id}/policy` → `text/yaml`,
`Content-Disposition: attachment; filename="<kürzel>.yaml"`, `Cache-Control: no-store`.

### 5.7 Admin-Oberfläche

- Neuer Tab **Einrichtungen** im Agent-Modul (neben *Actions*) mit Liste der Einrichtungen
  (Name, Vorlage, Agent, Stand „Host-Datei aktuell?“ nicht prüfbar → nur Änderungsdatum) und Button
  **Neue Einrichtung**. Im Tab *Actions* zusätzlich ein Button **Mit Assistent einrichten**.
  Von einer Einrichtung erzeugte Actions zeigen in ihrer Detailseite einen Hinweis „verwaltet von
  Einrichtung X“ mit Link; manuelles Bearbeiten bleibt möglich, wird aber beim nächsten Speichern
  der Einrichtung überschrieben (Hinweis).
- Im Tab *Einrichtungen* ein Bereich **Vorlagen**: Liste, Neu (Baukasten), Duplizieren, Bearbeiten
  (nur eigene), Löschen (nur eigene), Export/Import JSON.
- **Assistent** als eigene Seite mit `sw-step-display`:
  1. **Vorlage** wählen (Kacheln; „Eigene Vorlage erstellen“ führt in den Baukasten und danach
     zurück).
  2. **Grunddaten**: Name, Kürzel (Vorschlag aus Vorlage, live geprüft), Agent-Host (für spätere
     Hooks und Capability-Prüfung, optional).
  3. **Host-Werte**: nur die Felder, die der Blueprint braucht: Container-Namen (Hinweis
     `docker ps --format '{{.Names}}'`), Pfade als Textfeld; der Ordner-Browser
     (`muwa-agent-host-path-field`) wird **nur** angeboten, wenn der Nutzer in diesem Schritt
     ausdrücklich bestätigt „Agent und MuckiSafe laufen auf demselben Host“ (Entscheidung des
     Users; der Browser zeigt den Host des MuckiSafe-Containers, nicht den des Agents). Die
     Bestätigung wird in der Einrichtung gespeichert (`values.sameHost`). Ohne Bestätigung, ohne
     ACL `muwa_agent.system_backup` oder ohne Host-Mount: nur Textfeld. Unit, URL,
     Host-IP/Bereich (Vorschlag: `127.0.0.0/8` bei `localhost`/`127.*`, sonst Feld für öffentliche
     IP), DB-Name/User.
  4. **Optionen**: Dumps behalten, Maximalgröße, `maxEntries` je großem Ordner, Fail backup on
     error, Timeouts. Alles vorbelegt.
  5. **Ergebnis** (§5.6). Speichern legt Einrichtung und Actions an.
  6. **Hooks (optional)**: Facility-Repository und Agent wählen → ein Hook je erzeugter Phase.
     Phasen-Budget = Action-Default-Timeout, `finally` höchstens 600. **Ein Repository pro
     Dienst** (Entscheidung des Users): Hat das Repository schon einen Hook für eine benötigte
     Phase, der nicht zu dieser Einrichtung gehört, oder Legacy-Kommandos, bricht der Schritt
     vor dem ersten Schreiben ab und nennt Phase und belegende Action. Achtung:
     `RepositoryHookConfigurator::save()` ersetzt einen bestehenden Hook derselben Phase heute
     stillschweigend. Die Prüfung „gehört der Hook zu dieser Einrichtung?“ muss deshalb der
     `SetupConfigurator` vorher selbst machen (über `hookIds`).
- **Baukasten** als eigene Seite, Fragen in der Reihenfolge aus §5.2 („Läuft als?“, „Datenbank?“,
  „Eigenes Backup-Kommando?“, „Ordner“, „Health-Check?“), mit einer Live-Vorschau der Schritte, die
  daraus entstehen (Klartext, keine Aliase).
- ACL: Lesen mit `muwa_agent.viewer`; Einrichtungen und Vorlagen schreiben mit
  `muwa_agent.editor` (wie Actions); Hooks im Schritt 6 zusätzlich die bestehenden Hook-Rechte.

### 5.8 Erneut öffnen, ändern, löschen

- Öffnen lädt Einrichtung in den Assistenten (Kürzel gesperrt). Nach Änderungen:
  1. Ergebnis-Seite zeigt die neue YAML, markiert geänderte Zeilen gegenüber `policyHash`-Stand
     (*Builder:* einfacher Zeilen-Diff genügt) und sagt, ob `install.sh` nötig ist (Pfade/
     Destinations geändert) oder `reload` reicht.
  2. **Reihenfolge-Warnung:** Actions mit neuen Aliasen schlagen fehl, bis die neue Datei auf dem
     Host liegt. Speichern aktualisiert die Actions sofort; die Seite sagt das deutlich und
     empfiehlt, die Datei direkt danach zu installieren.
- **Actions lassen sich im Bestand nicht löschen**: Es gibt nur `ActionConfigurator::save()`, die
  generische API ist gesperrt (`AgentEntityWriteGuardSubscriber`), und Jobs verweisen mit
  `ON DELETE RESTRICT` auf Actions und werden nie gelöscht. *Meine Entscheidung:* Der Assistent
  löscht keine Actions, er **deaktiviert und löst sie ab** (`enabled = false`, aus `actionIds`
  entfernt). Die Job-Historie bleibt vollständig. Dafür bekommt `ActionConfigurator` keine
  Delete-Methode; Deaktivieren ist ein normales `save()` mit `enabled = false`.
- Actions werden in place aktualisiert (gleiche ID/technischer Name). Entfällt eine Phase (z. B.
  Health-Check abgewählt), wird ihr Hook gelöscht und ihre Action deaktiviert und abgelöst; kommt
  eine hinzu, wird eine neue Action angelegt (technischer Name nach §5.3, ggf. mit Zähler) und,
  falls Repository/Agent gesetzt, ihr Hook.
- Wird beim erneuten Öffnen ein anderes Repository oder ein anderer Agent gewählt, werden die
  Hooks am alten Repository gelöscht und am neuen angelegt (mit der Prüfung aus §5.7, Schritt 6).
- Löschen einer Einrichtung löscht nach Bestätigung ihre Hooks, deaktiviert ihre Actions und
  zeigt den Befehl zum Entfernen der Host-Datei (`sudo rm /etc/mucki-agent/policies/<kürzel>.yaml`
  + `install.sh`). Solange ein Job einer ihrer Actions `queued`/`running`/`claimed` ist, werden
  weder Hooks gelöscht noch Actions deaktiviert (Fehlermeldung „läuft gerade“). Diese Prüfung
  fehlt im Bestand auch beim Hook-Löschen; der `SetupConfigurator` macht sie selbst.
- Alle Schreibvorgänge einer Einrichtung (Einrichtung, Actions, Hooks) in einer Transaktion.

### 5.9 Mitgelieferte Vorlagen

Abgeleitet aus `examples/policies/*.yaml` und `examples/actions/*.json`:

| Vorlage | Blueprint in Kürze |
|---|---|
| Nextcloud | docker, MariaDB (eigener Dump-Ordner), Ordner „Daten“ (rekursiv, groß) und „Konfiguration“ (`config.php`), Health-Check post `/status.php` 200, `jsonFields installed=true, maintenance=false` |
| Immich | docker, PostgreSQL (Dump in Unterordner `backups` von „Upload“), Ordner Upload/Thumbs/Encoded-Video/Profile (rekursiv, groß) |
| Paperless-ngx | docker, keine DB (wird per Facility-DB-Backup gesichert, Hinweis), Ordner data/media/export/consume nur prüfen (`grantRead = false`), Health-Check post `/` 200/302 mit `302: /accounts/login/?next=/` |
| Bitwarden | docker, `containerCommand` `/backup-db.sh` in `mssql`, Ausgabe `bwdata/mssql/backups/*.BAK`, Ordner „Installation“ mit Pflichtdateien aus dem Beispiel |
| Jellyfin | systemd `jellyfin.service`, stoppen, Ordner Daten (`data/jellyfin.db`) und Konfiguration, Health-Check finally `/System/Info/Public` |
| Datenbank-Container + Verzeichnisse | docker, Engine wählbar (MariaDB/PostgreSQL), eigener Dump-Ordner, frei hinzufügbare Ordner, Health-Check optional |

### 5.10 Tests und Abgleich mit dem Go-Agent

- PHPUnit: je mitgelieferter Vorlage mit Beispielwerten eine erwartete YAML und erwartete
  Action-JSONs (Snapshot). Validatoren mit Grenzfällen (Alias-Länge, Hex-Containername,
  Shell-`argv`, CIDR nicht kanonisch, Pfad `/`).
- **Kreuztest:** Die PHP-Snapshots liegen zusätzlich unter Go-Testdaten
  (`agent/internal/primitives/testdata/generated/*.yaml`, weil die Section-Decoder in
  `primitives` registriert werden; genauer Ort dem Builder überlassen); ein Go-Test lädt sie mit dem echten
  Policy-Loader (alle zusammen in einem Verzeichnis, also auch Alias-Eindeutigkeit über Dateien)
  und die Action-Snapshots mit dem echten Action-Validator. Ein PHPUnit-Test prüft, dass die
  Go-Testdaten dem aktuellen PHP-Output entsprechen. Damit fällt jede Abweichung in einer der
  beiden Test-Suites auf.
- Jest für die Admin-Komponenten nur, wo Logik steckt (Schritt-Validierung, Baukasten-Vorschau).

### 5.11 Version

Plugin `0.6.0` (neue Entities und Migrationen). CHANGELOG und README um den Assistenten ergänzen;
`configuration-guide.md` bekommt am Anfang einen Hinweis auf den Assistenten.

## 6. Dem Builder überlassen

- Komponenten- und Routennamen, Migrations-Zeitstempel, Snippet-Texte (DE/EN).
- Genaues Layout der Kacheln, der Vorschau und des Diffs.
- Exaktes JSON-Schema des Blueprints, solange es die Bausteine aus §5.2 abbildet und versioniert ist.
- Formatierung des YAML-Kopfkommentars.
- Ob die Host-Befehle zusätzlich als `.sh` herunterladbar sind (nice to have).
