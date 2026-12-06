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
