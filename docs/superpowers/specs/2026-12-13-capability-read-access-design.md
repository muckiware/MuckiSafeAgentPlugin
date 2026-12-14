# Lesen per Capability statt ACL für Einrichtungen (Design)

Stand: 13.12.2026 · Plugin `MuckiSafeAgentPlugin` (aktuell 0.8.3) · Ziel 0.9.0, Agent gleichzeitig

## 1. Anlass und Zweck

Eine Einrichtung (Setup-Assistent) erzeugt heute vor jedem Backup `filesystem.acl.read`-Schritte.
Der Go-Agent (root auf dem Host) setzt dabei an jedem Ordner und jeder Datei einen POSIX-ACL-Eintrag
`user:<principal>:r(x)` und erweitert die ACL-Maske. Die Maske erscheint im sichtbaren Modus als
Gruppenbits. Aus `0600` wird `0640`, aus `0700` wird `0750`.

Auf der Hermes-Instanz (`/opt/hermes/data`) hat das am 12.12.2026 alle 12 privaten SSH-Schlüssel
unbrauchbar gemacht: OpenSSH verwirft Schlüssel mit `st_mode & 077 != 0` („UNPROTECTED PRIVATE KEY
FILE“). Henrys Bestandsaufnahme (nur lesend) zeigte weitere Schwächen des ACL-Wegs:

- Der Besitzer setzt mit jedem `chmod` die Maske zurück. Hermes macht beim Speichern von
  `auth.json` ein `chmod 0700 /opt/data`, dadurch steht die Maske an der Wurzel auf `---`, und der
  Grant ist wirkungslos.
- Dateien, die nach einem Lauf entstehen, haben keinen Eintrag.
- Die Einträge bleiben dauerhaft. UID 33 ist auf dem Host `www-data`, der Webserver-Benutzer.
- Auf Hermes allein tragen 208.981 Objekte einen Eintrag `user:33`. Bei 938 vorher privaten
  Objekten ist die Maske erweitert.

**Schlüsselbefund:** Das MuckiSafe-Image startet **jeden** restic-Lauf über `restic-select.sh`
(MuckiSafe-Repo `docker/restic-select.sh`). Liegt `CAP_DAC_READ_SEARCH` im Bounding-Set des
Containers (Standard-Compose seit der Systemsicherung, `cap_add`), liest restic alle Dateien ohne
ACL. Den Host-Mount `/:/host:ro` hat jede Standardinstanz ebenfalls. Die ACL ist in solchen
Instanzen für restic überflüssig, sie wird nur noch von `filesystem.assert-readable` (prüft als
UID 33 ohne Capability), vom Ordner-Browser und von alten Instanzen ohne `cap_add` gebraucht.

**Zweck:** Eine Sicherung verändert nie wieder die Rechte privater Dateien auf dem Host. Daten
werden, wo möglich, per Capability gelesen. Bestehende Grants lassen sich zurücknehmen. Das gilt
allgemein für alle Einrichtungen, nicht nur für Hermes.

## 2. Ziele, Nicht-Ziele, Anti-Ziele

**Ziele**

- Jede Einrichtung hat einen **Lesemodus**: `capability` oder `acl` (Notlösung). Das Plugin bestimmt
  ihn, die Admin-Oberfläche zeigt ihn an.
- Im Modus `capability`:
  - Die Einrichtung erzeugt keine `acl.read`-Schritte.
  - Die Einrichtung trägt ihre Quellen selbst als `/host/<pfad>` in das gebundene
    Facility-Repository ein. Override-Mounts pro Dienst entfallen.
  - Pre-/Post-/Finally-Hooks (Dumps, Container/Dienst stoppen, Health-Checks) bleiben wie heute.
  - `filesystem.assert-readable` prüft so, wie restic tatsächlich liest: als Principal mit
    `CAP_DAC_READ_SEARCH`.
- Im Modus `acl`:
  - `acl.read` erweitert keine sichtbaren Rechte mehr. Objekte, bei denen sich der sichtbare Modus
    ändern würde, werden übersprungen.
  - Die Lücken werden mit Anzahl und Pfaden gemeldet.
  - Ein Trockenlauf zeigt die Lücken vor dem ersten Backup.
- Neue Aktion **„Leserechte zurücknehmen“**: entfernt die vom Agent gesetzten Einträge und
  stellt die sichtbaren Rechte wieder her. Sie hat einen Trockenlauf und berichtet das Ergebnis.
- Bestehende Einrichtungen lassen sich mit einem Klick auf `capability` umstellen. Dabei werden
  die vorhandenen Override-Pfade im Repository erkannt und ersetzt.

**Nicht-Ziele**

- Keine Pre-/Post-Hooks für Systemsicherungen (Datenbank-Besitzer legen dort ihre Dumps selbst ab,
  siehe Systemsicherungs-Spec).
- Keine Änderung an Facility (`MuckiFacilityPlugin`).
- Kein automatisches Zurücknehmen von Grants ohne Klick des Nutzers.
- Kein eigener Capability-Weg für Agents auf anderen Hosts als MuckiSafe (siehe Rahmenbedingungen).
- macOS bleibt außen vor (wie bisher bei ACL-Primitives).

**Anti-Ziele** (wären trotz „funktioniert“ ein Fehlschlag)

- Ein Lauf ändert den sichtbaren Modus (`st_mode`) einer Datei oder eines Ordners auf dem Host,
  ohne dass jemand das für diesen Ordner ausdrücklich erlaubt hat (Schalter aus §5.6; im Modus
  `capability` nie).
- Das Shopware-Recht „Facility-Repository bearbeiten“ reicht bis zu beliebigen Host-Dateien. Nur
  Pfade, die eine Einrichtung oder Systemsicherung besitzt, dürfen unter `/host` liegen.
- Instanzen ohne `cap_add` oder mit Agent auf einem anderen Host verlieren ihre Sicherungen.
- Lücken im Backup entstehen still, ohne Meldung.
- Die Rücknahme entfernt ACL-Einträge anderer Benutzer/Gruppen oder außerhalb der Ordner der
  Einrichtung. (Einträge für die Principal-UID selbst lassen sich nicht nach Herkunft
  unterscheiden; siehe §5.7.)

## 3. Rahmenbedingungen

- `/host` ist der Host des **MuckiSafe-Containers**. Läuft der Agent auf einem anderen Rechner,
  helfen weder `/host` noch die Capability. Das kennt die Einrichtung schon als Bestätigung
  `values.sameHost` (Setup-Wizard-Spec §5.7 Schritt 3).
- Die Capability ist im Container nur nutzbar, wenn `CapBnd` Bit 2 gesetzt ist und
  `NoNewPrivs = 0`. Prüfbar über `HostEnvironment::hasReadCapabilityInBoundingSet()` /
  `hasNoNewPrivileges()` / `isHostMounted()`. Das prüft der `app`-Container. Der `scheduler` hat
  laut Compose dieselben Einstellungen, ist aber vom `app`-Container aus nicht prüfbar.
- Der Host-Source-Guard (`SystemBackupHostSourceGuardSubscriber`) lässt `/host`-Backup-Pfade nur zu
  - bei Inserts mit der Markierung `SystemBackupWriteContext`,
  - bei Updates mit Markierung oder wenn das Repository in `muwa_agent_system_backup` verknüpft ist.

  Repository-, Restore- und Dump-Pfade unter `/host` sind immer verboten. Das bleibt so.
- Einrichtungen schreiben heute **keine** Backup-Pfade in Facility. Hooks schreibt nur
  `SetupHookWriter` (Schritt 6), ein Hook pro Repository und Phase.
- Policy-Dateien prüft der Go-Agent streng: Unbekannte Keys sind Fehler. Ein neuer Key in
  `checks` braucht also eine neue Agent-Version. Neue `paths`/`destinations` brauchen
  `sudo ./install.sh`, sonst genügt `systemctl reload mucki-agent`.
- `asPrincipal` (agent `primitives/fs_linux.go`) wechselt per `setfsuid`/`setfsgid`. Der Kernel
  löscht dabei die FS-Capabilities aus dem effektiven Set. Der Thread behält sie im Permitted-Set
  (reale UID bleibt 0) und kann `CAP_DAC_READ_SEARCH` per `capset` wieder anheben.
- `grantRead` ändert Inodes mit Hardlinks nie (0.8.1). Default-ACLs setzt der Agent nie.
- Shopware 6.6 und 6.7 müssen funktionieren. In Agent-Plugin und Facility committet der User selbst.

## 4. Ansätze

| | Ansatz | Bewertung |
|---|---|---|
| **A** | **Lesemodus pro Einrichtung, vom Plugin bestimmt.** Capability vorhanden und `sameHost` bestätigt → Modus `capability`: keine ACL-Schritte, `/host`-Quellen von der Einrichtung geschrieben, Guard gibt sie frei, `assert-readable` mit Capability. Sonst Modus `acl` mit Überspringen und Lückenbericht. Rücknahme als neue Agent-Primitive über einen Job wie den Prepare-Job aus 0.8.0. | Eine Stelle entscheidet, der Modus ist sichtbar und steckt in Actions und Policy. Ändert sich der Container, muss die Einrichtung neu gespeichert werden (Statusprüfung warnt). **Vom User gewählt.** |
| B | Der Agent entscheidet zur Laufzeit, ob er `acl.read` überspringt. | Der Agent sieht die Capabilities des MuckiSafe-Containers nicht, müsste raten. Unsichtbar für den Nutzer. Verworfen. |
| C | `acl.read` ganz entfernen, Capability ist Pflicht. | Bricht Instanzen ohne `cap_add` und Agents auf anderen Hosts (Anti-Ziel). Verworfen. |

Zur Datenquelle im Modus `capability`:

| | Quelle | Bewertung |
|---|---|---|
| (a) | Override-Mount pro Dienst wie heute. | Kein Guard-Eingriff, aber Compose-Änderung und Neustart pro Dienst. |
| **(b)** | **`/host/<pfad>` direkt.** | Kein Mount nötig. Der Guard muss Repositories einer Einrichtung freigeben. Das hebt Entscheidung 1b der Systemsicherungs-Spec bewusst auf, gibt aber keine neue Leseberechtigung, denn der Container liest `/host` ohnehin. **Vom User gewählt.** |

## 5. Entschiedene Teile des Wie

Vom User entschieden: Grundsatz Capability zuerst, `acl.read` nur als Notlösung (§2), Ansatz A,
Quelle (b), Rechte-Erweiterung als Opt-in pro Ordner mit Bestandsschutz (§5.6), Lücken als
Warnstatus am Agent-Lauf plus Badge (§5.6a). Alles mit **[Vorschlag]** ist ein Vorschlag von Claude, den der User beim Lesen dieses
Dokuments prüft.

### 5.1 Lesemodus bestimmen

- Neues Feld an der Einrichtung: `readMode` (`capability` | `acl`), gespeichert und beim Kompilieren
  gesetzt.
- `capability` genau dann, wenn alle Bedingungen gelten:
  - `values.sameHost === true`
  - `/host` ist eingehängt
  - Bit 2 von `CapBnd` ist gesetzt
  - `NoNewPrivs = 0`

  Sonst gilt `acl`.
- **[Vorschlag]** Der Nutzer kann den Modus nicht erzwingen. Ein manuelles „trotzdem ACL“ hat
  keinen Anwendungsfall und öffnet wieder die Fehlerklasse.
- Die Statusprüfung (vorhandene Route der Systemsicherung) zeigt zusätzlich Einrichtungen mit
  `readMode = capability`, wenn die Bedingungen nicht mehr erfüllt sind. Hinweis: „Container hat
  die Capability nicht mehr. Backups dieser Einrichtungen scheitern mit nicht lesbaren Dateien.
  Compose prüfen oder Einrichtung neu speichern (wechselt auf ACL).“

### 5.2 Modus `capability`: erzeugte Actions und Policy

- `ActionBuilder::preSteps` lässt `acl.read` weg. Die Prüfschritte `assert-readable` bleiben.
- `buildPrepare` erzeugt eine Action nur mit `assert-readable`-Schritten. **[Vorschlag]** Der Knopf
  in Schritt 6 / im Kontextmenü heißt dann „Zugriff prüfen“ statt „Leserechte jetzt setzen“.
- `PolicyBuilder::checks`: Ordner-, Kommando-Ausgabe- und Dump-Checks bekommen einen neuen Key, der
  `assert-readable` sagt, dass es mit `CAP_DAC_READ_SEARCH` prüfen soll. Name nach Wahl des
  Entwicklers, z. B. `readCapability: dacReadSearch`. Der Key steht in der Policy, nicht in der
  Action, weil die Policy auf dem Host root gehört und die Sicherheitsgrenze ist.
- Principal und Destinations bleiben (Dumps gehören weiter dem Principal, Modus ≤ `0644`).
- Die Host-Anleitung (`HostInstructionsBuilder`) nennt die nötige Agent-Mindestversion (wie bei
  `docker.container.control`).

### 5.3 Modus `capability`: Quellen im Facility-Repository

- Beim Binden der Hooks (Schritt 6, `SetupHookWriter::attach` bzw. `SetupConfigurator`) schreibt die
  Einrichtung je Quellordner einen Backup-Pfad `HostPath::toSource(<ordner-root>)` in das gewählte
  Facility-Repository. Das passiert in einem frischen Kontext mit einer neuen Markierung (analog
  `SystemBackupWriteContext`).
- Quellen sind **[Vorschlag]** **alle Ordner der Blaupause** (unabhängig von `grantRead`, das nur
  „ACL setzen ja/nein“ bedeutet; Paperless hat z. B. nur Ordner mit `grantRead = false`) **plus der
  eigene Dump-Pfad** (`values.dumpPath` bei `dumpLocation own`), sofern er nicht schon unter einem
  Ordner liegt. Der Ausgabeordner des Container-Kommandos ist ein Ordner der Blaupause und damit
  abgedeckt. Liegt ein Pfad unter einem anderen Quellpfad, wird nur der obere geschrieben.
- Die Einrichtung merkt sich die IDs ihrer Backup-Pfad-Einträge (z. B. neues Feld
  `backupPathIds`). Sie ersetzt und löscht nur eigene Einträge, fremde bleiben.
- Lösen der Hooks, Wechsel des Repositories oder Löschen der Einrichtung entfernt die eigenen
  Einträge im alten Repository (analog zu den Hooks, Setup-Wizard-Spec §5.8).
- **[Vorschlag]** Das Binden im Modus `capability` verlangt zusätzlich die ACL
  `muwa_agent.system_backup`. Das ist dasselbe Recht, das den Host-Ordner-Browser freischaltet:
  Wer `/host`-Quellen anlegt, braucht das Host-Recht.

### 5.4 Guard

- Erweiterung von `SystemBackupHostSourceGuardSubscriber`:
  - **Inserts und Updates** mit der neuen Einrichtungs-Markierung sind erlaubt.
  - **Updates ohne Markierung** an einem Repository, an das eine Einrichtung mit
    `readMode = capability` gebunden ist (Hooks dieser Einrichtung zeigen auf das Repository),
    sind nur erlaubt, wenn jeder `/host`-Pfad gleich einem Quellpfad dieser Einrichtung ist.
    Hintergrund: Facility schickt beim Speichern im Admin die Backup-Pfade unverändert mit. Das muss
    weiter gehen, ein neuer beliebiger `/host`-Pfad aber nicht.
  - Systemsicherungen: Verhalten unverändert. **[Vorschlag]** Die gleiche Verschärfung
    („nur der eigene Host-Pfad“) für verknüpfte Systemsicherungs-Repositories als separater
    Folgepunkt, nicht in diesem Paket.
- Fehlercode und Meldung bleiben `MUWA_AGENT_HOST_SOURCE_FORBIDDEN`. Die Meldung nennt künftig
  „Systemsicherung oder Einrichtung“.

### 5.5 Agent: `filesystem.assert-readable` mit Capability

- Neuer Policy-Key am Check (§5.2). Ist er gesetzt, hebt `asPrincipal` nach dem Identitätswechsel
  `CAP_DAC_READ_SEARCH` im effektiven Set des gesperrten Threads an (nur dieses eine Recht). Danach
  läuft die Prüfung wie bisher.
- Ohne den Key: Verhalten unverändert.

### 5.6 Agent: `filesystem.acl.read` ohne sichtbare Rechteänderung (Modus `acl`)

- `grantRead` berechnet die neue ACL wie heute. **Ändert sich dadurch der sichtbare Modus**
  (Gruppenbits = Maske bzw. `group::`), wird das Objekt übersprungen und nicht geschrieben.
- Ordner, die übersprungen werden: Der Principal kann den Teilbaum ohnehin nicht betreten. Der
  Walker steigt nicht hinab und meldet den Ordner als eine Lücke, inklusive Anzahl der darunter
  nicht besuchten Einträge, falls bekannt (sonst „Teilbaum“).
- Ist der Principal schon lesefähig (`canRead`), ändert sich wie heute nichts.
- **Lückenbericht:** Am Ende des Schritts schreibt die Primitive eine Zusammenfassung in den
  Stdout-Tail des Jobs: Anzahl übersprungener Dateien und Ordner, die ersten N Pfade (relativ zur
  Wurzel, N nach Tail-Größe, z. B. 50).
- **[Vorschlag]** Lücken lassen den Schritt **nicht** scheitern. Das Backup läuft mit Bericht. Die
  folgende `assert-readable`-Prüfung scheitert ohnehin, wenn ein Pflichtpfad
  (`requiredRelativePaths` / Wurzel) betroffen ist. Ein harter Fehler bei jeder Lücke würde Dienste
  mit einzelnen privaten Dateien komplett ohne Backup lassen.
- **Opt-in pro Ordner (User-Entscheidung 1A):** Neuer Ordner-Schalter in der Einrichtung
  (Schritt „Optionen“) „Sichtbare Rechte erweitern erlauben“. Ist er an, verhält sich `acl.read`
  für diesen Ordner wie bis 0.8.3 (erweitert die Maske). Er ist nur im Modus `acl` wirksam und
  sichtbar. Übergabe an den Agent als Step-Parameter von `acl.read` (z. B. `widenMode: true`);
  ohne ihn gilt Überspringen.
  - Neue Einrichtungen: aus.
  - **Bestandsschutz:** Die Migration auf 0.9.0 schaltet ihn für alle Ordner bestehender
    Einrichtungen ein, die danach im Modus `acl` landen würden (`sameHost` nicht bestätigt oder
    Capability fehlt), damit laufende Sicherungen nicht ausfallen. Solche Einrichtungen bekommen
    ein Warn-Badge „Erweitert Dateirechte auf dem Host“ mit Verweis auf „Auf Capability
    umstellen“ bzw. den Schalter.
  - Einrichtungen, die `capability` erfüllen könnten, bekommen den Schalter nicht; für sie gilt
    der Umstellen-Hinweis aus §5.9. Bis zum Umstellen laufen ihre alten Actions unverändert.
  - Der Agent-Default ist Überspringen. Eine alte Action ohne den Parameter, die auf einen neuen
    Agent trifft, überspringt also. **[Vorschlag]** Deshalb schreibt die Migration bei den
    Einrichtungen mit Bestandsschutz die Actions sofort neu (mit `widenMode: true`); die Policy
    ändert sich dadurch nicht. Die Host-Anleitung nennt die Reihenfolge: Plugin aktualisieren,
    dann Agent.

### 5.6a Lücken sichtbar machen (User-Entscheidung 2A)

- Das Job-Ergebnis des Agents bekommt eine Warnung „mit Lücken“ (Anzahl übersprungener Objekte je
  Schritt). Das Plugin speichert sie am Agent-Lauf (`AgentBackupRun`, neues Feld bzw. Warnstatus,
  mit Migration) und am Job.
- Die Einrichtungsliste zeigt ein Badge mit dem letzten Lückenstand (Anzahl, Zeitpunkt, Link zum
  Job-Protokoll mit den Pfaden).
- Facility bleibt unverändert, die Ergebnis-Mails melden Lücken also nicht (bewusst).
- Format der Erweiterung im Job-Protokoll Agent↔Plugin: dem Entwickler überlassen, aber
  abwärtskompatibel (ältere Agents liefern das Feld nicht, ältere Plugins ignorieren es).
- **Trockenlauf:** neuer Step-Parameter `dryRun: true` für `acl.read`. Er berechnet dasselbe, schreibt
  nichts und berichtet. Die Prepare-Action im Modus `acl` bekommt einen Admin-Knopf „Lücken
  prüfen“, der sie als Trockenlauf startet.

### 5.7 Agent: neue Primitive `filesystem.acl.revoke`

- Parameter wie `acl.read` (`pathAlias`, `principalAlias`, optional `relativePath`, `dryRun`).
  Gleicher descriptor-relativer Walker, gleiche Grenzen (`maxDepth`, `maxEntries`). Symlinks und
  Spezialdateien werden nie angefasst.
- Je Objekt:
  - Entfernt den Eintrag `user:<principal-uid>`.
  - Bleiben danach keine benannten Einträge (`user:`/`group:` mit ID) übrig, wird die Access-ACL
    vollständig entfernt (`fremovexattr system.posix_acl_access`). Der sichtbare Modus fällt dann
    auf die Basisrechte zurück (`group::` statt Maske).
  - Bleiben andere benannte Einträge, wird die Maske auf die Vereinigung der Gruppenklasse neu
    berechnet (wie `setfacl -x`).
- Hardlinks: unverändert lassen (der Agent hat dort nie geschrieben). Default-ACLs: unverändert.
- Bericht im Stdout-Tail:
  - Anzahl geänderter Objekte
  - Anzahl Objekte, deren sichtbarer Modus sich dadurch geändert hat
  - Anzahl Objekte mit fremden Einträgen (beibehalten)
- **Was entfernt wird [Vorschlag]:** alle Einträge `user:<principal-uid>` unterhalb der
  **aktuellen** Ordner (und des eigenen Dump-Pfads) der Einrichtung, ohne Protokoll, wer sie gesetzt
  hat. Ein von Hand gesetzter Eintrag für dieselbe UID ist nicht unterscheidbar und verschwindet
  ebenfalls. Der Bestätigungsdialog warnt davor, der Trockenlauf zeigt die Anzahl. Grants unter
  früheren Pfaden oder mit früherer Principal-UID deckt die Aktion nicht ab (Doku: `setfacl -R -x
  u:<uid> <pfad>` von Hand).
- **[Vorschlag]** Henrys „Modus vorher = nachher“-Prüfung lässt sich nicht wörtlich umsetzen, weil
  der Modus vor dem ersten Grant nicht bekannt ist. Der Bericht über geänderte Modi und der
  Trockenlauf ersetzen sie.

### 5.8 Admin

- Einrichtungsliste und Assistent zeigen den Lesemodus als Badge („Capability“ / „ACL
  (Notlösung)“) mit kurzem Hinweis, warum.
- Kontextmenü der Einrichtung:
  - „Zugriff prüfen“ (`capability`) bzw. „Lücken prüfen“ (`acl`, Trockenlauf)
  - „Leserechte zurücknehmen“ (Trockenlauf, dann bestätigen und ausführen)
  - „Auf Capability umstellen“ (§5.9)
- Ausführung als Job wie der Prepare-Job aus 0.8.0: `muwa_agent_job.kind` erhält einen weiteren
  Wert (z. B. `revoke`). Der Job läuft als `pre`, ohne Run und ohne Repository, ACL
  `muwa_agent.executor`, abgelehnt bei beschäftigtem Agent. Die Action
  `setup-<kürzel>-revoke` wird wie die Prepare-Action beim Speichern erzeugt, für jede Einrichtung,
  die Ordner mit `grantRead` hat. Sie gilt unabhängig vom Modus, weil auch frühere Grants
  zurückgenommen werden sollen.
- Lückenbericht und Rücknahme-Bericht kommen aus dem Stdout-Tail des Jobs.

### 5.9 Umstellen bestehender Einrichtungen

- Nach dem Update auf 0.9.0 behalten bestehende Einrichtungen ihre Actions, bis sie neu gespeichert
  werden. Die Einrichtungsliste zeigt bei Einrichtungen, die `capability` erfüllen könnten, aber
  noch ACL-Schritte haben, einen Hinweis.
- „Auf Capability umstellen“ (Dialog):
  1. Kompiliert die Einrichtung im Modus `capability` neu (Actions ohne `acl.read`, Policy mit
     Capability-Key; neue YAML wie beim normalen Speichern).
  2. Zeigt die vorhandenen Backup-Pfade des gebundenen Repositories. Pfade, die gleich einem
     Quellordner der Einrichtung sind (Override-Konvention `<pfad>:<pfad>:ro`), sind zum Ersetzen
     durch `/host<pfad>` vorausgewählt.
  3. Bietet direkt danach „Leserechte zurücknehmen“ an.
  4. Hinweis: Den Override-Mount des Dienstes kann man danach entfernen.
  5. **[Vorschlag]** Hinweis zu Snapshots: restic gruppiert nach Host und Pfaden. Mit dem Wechsel
     zu `/host/<pfad>` beginnt eine neue Snapshot-Gruppe, die alte wird je nach Forget-Einstellung
     nicht mehr ausgedünnt, und der erste Lauf liest ohne Parent-Snapshot alles neu. Die Doku
     beschreibt das einmalige Aufräumen der alten Gruppe von Hand. Kein automatischer Schritt.
- Reihenfolge-Hinweis im Dialog: zuerst die neue Policy auf dem Host einspielen (Agent-Version!),
  dann zurücknehmen.

### 5.10 Doku

- `docs/configuration-guide.md`: neuer Check-Key, `acl.revoke`, Verhalten von `acl.read`.
- `docs/action-dsl-v1.md` + `resources/schema/action/v1/action.schema.json`: neue Primitive,
  `dryRun`.
- README/Hinweis: Ordner mit Geheimnissen oder Besitzern, die selbst `chmod` ausführen, nur im
  Modus `capability` sichern.
- MuckiSafe-Repo (`docs/*-backup-prep`): Override-Mounts nur noch für Agents auf anderen Hosts
  bzw. ohne Capability. Commit dort durch den User.
- CHANGELOG 0.9.0, Agent-Version anheben.

## 6. Dem Entwickler überlassen

- Exakte Namen (Feld `readMode`, Policy-Key, Job-Kind, Markierungsklasse, Snippet-Keys).
- Wie `backupPathIds` gespeichert werden (Spalte vs. JSON in vorhandenem Feld) inkl. Migration.
- Größe N der Pfadliste im Bericht, Format der Zusammenfassung.
- Aufteilung in Plan-Tasks und Testabdeckung (Go: `-race`, Docker mit Repo-Mount; PHP Unit +
  Integration; Kreuztest Policy-Validator PHP↔Go für den neuen Key).

## 7. Offene Punkte

- E2E auf echtem Linux-Host (Hermes): Umstellen, Rücknahme, SSH-Schlüssel bleiben `0600`.
