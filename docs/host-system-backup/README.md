# Host-System sichern (Agent-Plugin)

Die vollständige Anleitung (Compose, Capability, Einrichtung, Restore, Sicherheit) steht an
**einer** Stelle: [MuckiSafe-Anleitung](https://github.com/muckiware/MuckiSafe/blob/main/docs/host-system-backup/README.md). Diese Seite
fasst nur die Plugin-Seite zusammen.

Schritt-für-Schritt-Anleitung für `/etc` (Englisch): [setup-etc.md](setup-etc.md).

## Tab "Mucki Agent > Systemsicherung"

- Drei Modi je Quelle (`/etc`, `/var`, weitere Pfade): **neu** (Repository wird angelegt),
  **übernehmen** (vorhandenes restic-Repository, Passwort wird geprüft), **verknüpfen**
  (vorhandenes Facility-Repository, unverändert).
- Vorgaben (Excludes, Aufbewahrung, Zeitplan) werden nur beim Einrichten, Übernehmen und
  "Vorgaben erneut anwenden" geschrieben; Änderungen in Facility überschreibt das Plugin nie.
- Voraussetzung: MuckiSafe-Compose mit `/host`-Mount und `cap_add: DAC_READ_SEARCH`,
  Facility >= 0.12.0.

## Recht

`muwa_agent.system_backup` (enthält `muwa_backup_repository:create`/`:update`, setzt
`muwa_agent.viewer` voraus).

## Sperre für `/host`-Quellen

Nur Systemsicherungen dürfen Backup-Pfade haben, die `/host` erreichen (auch `/` und relative
Pfade). Andere Facility-Backups werden mit `MUWA_AGENT_HOST_SOURCE_FORBIDDEN` abgewiesen.

## Abgrenzung: Setups im Lesemodus `capability`

Seit 0.9.0 lesen auch die Einrichtungen (Mucki Agent > Setups) ihre Quellen per
`CAP_DAC_READ_SEARCH` über `/host<pfad>`, wenn der Lesemodus `capability` gilt (gleicher Host,
`/host` gemountet, Capability im Container). Das ist keine Systemsicherung: Die Einrichtung
sichert Dienstdaten (Dumps, Container stoppen, Health-Check), die Systemsicherung `/etc`, `/var`
und weitere Systempfade. Die Einrichtung darf ihre `/host`-Quellen in das gebundene Repository
schreiben (die Sperre unten lässt nur diese Schreibwege der Einrichtung zu, andere Facility-
Backups bleiben abgewiesen); dafür braucht, wer speichert, das Recht `muwa_agent.system_backup`.
Override-Mounts je Dienst im MuckiSafe-Compose entfallen dann. Siehe README des Plugins,
Abschnitt "Read modes".

## Schalter

Ausschalten merkt sich je Sicherung Aktiv- und Zeitplan-Zustand, Einschalten stellt genau
diesen wieder her. Sicherungen, die der Schalter nie ausgeschaltet hat, bleiben unberührt;
Änderungen in Facility während "aus" werden vom gemerkten Zustand überschrieben.

## Bekannte Einschränkung

Der abgeleitete Exclude für das Backup-Repository stammt aus `/proc/self/mountinfo` und greift
nicht, wenn Host-`/var` eine eigene Partition ist. Dann Exclude manuell in Facility setzen oder
`BACKUP_REPOS_PATH` außerhalb `/var` legen.

## Wiederherstellen

Systemdateien werden als root auf dem Host zurückgespielt: mit einem auf dem Host installierten
restic gegen das Repository-Verzeichnis auf dem Host (`BACKUP_REPOS_PATH`). Die Pfade in den
Snapshots beginnen mit `/host/...`. Gezielt je Dienst in ein Zwischenverzeichnis
wiederherstellen und erst nach Prüfung zurückkopieren. Details im Abschnitt "Wiederherstellen"
der [MuckiSafe-Anleitung](https://github.com/muckiware/MuckiSafe/blob/main/docs/host-system-backup/README.md).
