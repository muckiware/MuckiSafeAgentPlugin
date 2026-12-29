# Setup-Vorlage „Time Machine“ – Design

Stand: 29.12.2026 · Status: Entwurf vom User freigegeben am 29.12.2026

## Absicht

MuckiSafe bringt seit [MuckiSafe#16](https://github.com/muckiware/MuckiSafe/pull/16) einen
optionalen Samba-Dienst `timemachine` mit, auf den Macs ihre Time-Machine-Backups schreiben. Wer
diesen Ordner mit restic sichert, während ein Mac schreibt, bekommt einen Snapshot aus
unterschiedlich alten Teilen des Disk-Images (`.sparsebundle`). Der Agent kann den Container für die
Dauer der Sicherung stoppen, eine passende Vorlage im Setup-Assistenten fehlt aber.

Ziel: Der Betreiber wählt „Time Machine“, trägt Containername und Ordner ein und ist fertig.

## Ziele

1. Neue eingebaute Vorlage `timemachine` im Setup-Assistenten.
2. `pre` stoppt nur den Samba-Container, `finally` startet ihn wieder.
3. Bestehende Installationen bekommen die Vorlage mit dem Plugin-Update.
4. Der Assistent nennt die typischen Fallen, bevor sie auftreten.

## Nicht-Ziele

- Macs, Passwörter oder Limits pro Mac in der Administration verwalten.
- Status oder letztes Backup je Mac anzeigen, Agent für macOS.
- Container automatisch erkennen, neue Primitives, Änderungen an Agent oder Facility-Plugin.

## Anti-Ziele

- `app`, `scheduler` oder `db` werden gestoppt. Das würde die Sicherung selbst abbrechen.
- Die Vorlage meldet „lesbar“, und die Sicherung ist trotzdem unvollständig, ohne dass es auffällt.
- Eine eigene Vorlage des Betreibers mit dem Namen `timemachine` wird überschrieben.

## Ansätze

1. **Eingebaute JSON-Vorlage plus Migration (gewählt).** Nutzt Blueprint, Assistent und Agent, wie sie
   sind. Keine neue Programmlogik.
2. **Nur eine Anleitung zum Selbstbauen.** Ganz ohne Code, aber jeder Betreiber muss die Leseprüfung
   und den Stopp selbst richtig einstellen.
3. **Container automatisch erkennen.** Bequemer, braucht aber neue Funktionen in Agent und Oberfläche
   für ein einziges Textfeld.

## Entwurf

### Vorlage `src/Resources/setup-templates/timemachine.json`

| Feld | Wert | Grund |
|---|---|---|
| `runtime` | `docker`, `stopDuringBackup: true` | Stopp und Start per `docker.container.control` |
| `database` | `none` | es gibt keine |
| `folders` | genau einer: `backups`, „Time-Machine-Sicherungen“, `recursive: true`, `grantRead: true`, `largeTree: false` | entspricht `TIME_MACHINE_PATH` |
| `requiredRelativePaths` | `["."]` | siehe unten |
| `foldersExtendable` | `false` | der Stopp schützt nur diesen Ordner |
| `healthCheck` | keiner | Samba spricht kein HTTP; der Agent prüft nach dem Start, ob der Container läuft |

**Leseprüfung nur am Hauptordner.** Ein Sparsebundle besteht aus sehr vielen Dateien. Mit `["."]`
prüft der Agent nur den Hauptordner und läuft nicht durch den ganzen Baum; `maxEntries` greift dann
im Modus `capability` nicht. Unlesbare Dateien meldet erst restic mit Exit-Code 3.

**Modus `capability` empfohlen.** Samba legt die Benutzerordner mit `0700` an und setzt das bei jedem
Start neu. ACLs wirken dort nicht zuverlässig. `grantRead` bleibt `true`, damit der Modus `acl` seine
Lücken wenigstens meldet.

### Texte

Die Beschreibung sieht der Betreiber bei der Auswahl, also **vor** der Eingabe. Deshalb stehen
Containername und Ordner dort. Der Hinweis (`notice`) erscheint erst im Ergebnis-Schritt.

- **Beschreibung:** Stopp und Start des Containers, üblicher Name `muckisafe-timemachine-1`, Ordner =
  `TIME_MACHINE_PATH`.
- **Hinweis:** gleicher Host bestätigen; Ordner nicht zusätzlich unter „Systemsicherung“; nachts
  sichern, weil Macs währenddessen nicht sichern können und ein laufendes Mac-Backup abbricht.

Die Vorlagentexte sind wie bei den übrigen Vorlagen nur deutsch.

### Auslieferung

Die Seed-Migration `Migration1796400100SeedSetupTemplates` ist auf bestehenden Installationen schon
gelaufen. Eine neue Migration ruft deren `seed()` erneut auf. `seed()` überschreibt nur Zeilen mit
`built_in = 1`; eine eigene Vorlage gleichen Namens bleibt. Dann fehlt dort die eingebaute Vorlage;
das ist gewollt.

Version `v0.11.0`. Agent ab 0.9.0 (Modus `capability`), ab 0.7.0 im Modus `acl`.

### Dokumentation

- Plugin: README, `docs/configuration-guide.md`, CHANGELOG.
- MuckiSafe (eigener PR): `docs/time-machine/README.md` sagt noch, das Stoppen komme erst mit Stage 2.
  Der Abschnitt „Wiring into MuckiSafe“ beschreibt künftig das Setup als empfohlenen Weg, der Weg über
  „Systemsicherung“ bleibt als Alternative ohne Stopp.

## Bekannte Grenzen

- Ein laufendes Mac-Backup wird durch den Stopp abgebrochen. Das Image ist dann in sich gleich alt,
  aber auf dem Stand einer unterbrochenen Verbindung.
- Nach dem Umbenennen des Compose-Projekts stimmt der Containername nicht mehr; der Agent meldet das
  mit `container_stop_failed`. Mit „Fail backup on error“ (im Assistenten voreingestellt) startet die Sicherung dann
  nicht.

## Vor der Veröffentlichung

Ein Durchlauf auf einem Linux-Host mit echtem Mac-Backup: Setup anlegen, sichern, Container läuft
danach wieder, Wiederherstellung aus restic lässt sich am Mac öffnen. Das kann nur der User
durchführen.

## Offen für die Umsetzung

Genauer Wortlaut in README und CHANGELOG.
