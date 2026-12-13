<?php declare(strict_types=1);
/**
 * MuckiSafeAgentPlugin
 *
 * @category   SW6 Plugin
 * @package    MuckiSafeAgent
 * @copyright  Copyright (c) 2026 by Muckiware
 * @license    MIT
 * @author     Muckiware
 *
 */
namespace MuckiSafeAgentPlugin\Service\Setup;

use MuckiSafeAgentPlugin\Service\Setup\Blueprint\Database;

/**
 * Produces the copy-paste shell commands the host admin runs. Commands only
 * contain values from SetupInput/blueprint and fixed text, never secrets.
 */
final class HostInstructionsBuilder
{
    public const TITLE_PREFIX = 'muwa-agent.setup.host.';
    private const POLICY_DIRECTORY = '/etc/mucki-agent/policies';

    /**
     * @return list<array{title: string, commands: list<string>}>
     */
    public function build(string $shortName, SetupInput $input, bool $pathsChanged): array
    {
        $steps = [];
        $dumpDirectory = $this->dumpDirectory($input);
        if ($dumpDirectory !== null) {
            $steps[] = $this->step('dumpDirectory', [$this->installDirectory($input, $dumpDirectory)]);
            $credentials = $this->credentials($input, $dumpDirectory);
            if ($credentials !== []) {
                $steps[] = $this->step('credentials', $credentials);
            }
        }
        $count = $this->countEntries($input);
        if ($count !== []) {
            $steps[] = $this->step('countEntries', $count);
        }
        if ($input->blueprint->runtime->stopsContainer()) {
            $steps[] = $this->step('containerControl', $this->containerControl($input));
        }
        if ($input->readMode === ReadMode::Capability) {
            $steps[] = $this->step('agentVersion', $this->agentVersion());
        }
        $steps[] = $this->step('install', $this->install($shortName, $pathsChanged));
        $sources = $this->sources($input, $dumpDirectory);
        if ($sources !== []) {
            $steps[] = $this->step('sources', $sources);
        }

        return $steps;
    }

    /**
     * @param list<string> $commands
     * @return array{title: string, commands: list<string>}
     */
    private function step(string $name, array $commands): array
    {
        return ['title' => self::TITLE_PREFIX . $name, 'commands' => $commands];
    }

    private function dumpDirectory(SetupInput $input): ?string
    {
        $database = $input->blueprint->database;
        if (!$database->hasDump()) {
            return null;
        }
        if (!$database->dumpsIntoFolder()) {
            return $this->stringValue($input->values, 'dumpPath');
        }
        $path = $this->folderPath($input, $database->dumpLocation['folderKey'] ?? '');
        $directory = $database->dumpLocation['directory'] ?? '.';

        return $directory === '.' ? $path : $path . '/' . $directory;
    }

    private function installDirectory(SetupInput $input, string $directory): string
    {
        return sprintf(
            'sudo install -d -o %d -g %d -m 0750 %s',
            $this->intValue($input->values, 'principalUid'),
            $this->intValue($input->values, 'principalGid'),
            $this->quote($directory)
        );
    }

    /** @return list<string> */
    private function credentials(SetupInput $input, string $dumpDirectory): array
    {
        $engine = $input->blueprint->database->engine;
        if ($engine !== Database::ENGINE_MARIADB && $engine !== Database::ENGINE_MYSQL) {
            return [];
        }
        $secretsPath = dirname($dumpDirectory) . '/secrets';
        $secrets = $this->quote($secretsPath);
        $file = $this->quote($secretsPath . '/backup.cnf');

        return array_merge([
            sprintf('sudo install -d -m 0750 %s', $secrets),
            sprintf('sudo tee %s >/dev/null <<\'EOF\'', $file),
            '[client]',
            'user=<DB-BENUTZER EINTRAGEN>',
            'password=<PASSWORT EINTRAGEN>',
            'EOF',
            sprintf('sudo chmod 0600 %s', $file),
            sprintf(
                '#    docker-compose.yml, Dienst der Datenbank:  - %s:/etc/mysql/backup.cnf:ro',
                $file
            ),
        ], $this->backedUpSecretsHint($input, $secretsPath));
    }

    /**
     * The secrets directory (next to the dump directory) may lie at or below
     * a folder of the setup and would then end up in the backup; the path is
     * kept, the admin only gets a hint.
     *
     * @return list<string>
     */
    private function backedUpSecretsHint(SetupInput $input, string $secretsPath): array
    {
        foreach ($input->blueprint->folders as $folder) {
            $folderPath = $this->folderPath($input, $folder->key);
            if ($secretsPath === $folderPath || str_starts_with($secretsPath, rtrim($folderPath, '/') . '/')) {
                return [sprintf(
                    '#    Achtung: %s liegt im gesicherten Ordner %s und landet damit im Backup;'
                    . ' das Verzeichnis besser ausserhalb der gesicherten Ordner anlegen.',
                    $this->quote($secretsPath),
                    $this->quote($folderPath)
                )];
            }
        }

        return [];
    }

    /** @return list<string> */
    private function countEntries(SetupInput $input): array
    {
        $commands = [];
        foreach ($input->blueprint->folders as $folder) {
            if ($folder->largeTree) {
                $commands[] = sprintf('sudo find %s | wc -l', $this->quote($this->folderPath($input, $folder->key)));
            }
        }

        return $commands;
    }

    /**
     * Mode capability needs agent 0.9.0 (readCapability in the policy, the
     * revoke maintenance job); an older agent rejects the policy key and,
     * until it is updated, every setup action with widenMode (action_rejected).
     * The plugin is updated first, the agent right after it.
     *
     * @return list<string>
     */
    private function agentVersion(): array
    {
        return [
            'mucki-agent --version',
            '#    Ergebnis muss 0.9.0 oder neuer sein (Policy-Schlüssel readCapability, Leserechte zurücknehmen).',
            '#    Reihenfolge: zuerst das Plugin im Shop aktualisieren, dann den Agent auf dem Host, dann diese Policy installieren.',
            '#    Den Agent unmittelbar nach dem Plugin aktualisieren: bis dahin scheitern Einrichtungs-Backups mit action_rejected'
            . ' (ein alter Agent kennt widenMode nicht).',
            '#    Beim Umstellen einer bestehenden Einrichtung beginnt im Facility-Repository eine neue Snapshot-Gruppe'
            . ' (/host-Pfade); die alte Gruppe wird nicht mehr ausgedünnt und kann einmalig von Hand aufgeräumt werden.',
        ];
    }

    /**
     * docker.container.control needs agent 0.7.0; a restart policy "always"
     * restarts the stopped container when the Docker daemon restarts.
     *
     * @return list<string>
     */
    private function containerControl(SetupInput $input): array
    {
        $version = $input->readMode === ReadMode::Capability ? [] : [
            'mucki-agent --version',
            '#    Ergebnis muss 0.7.0 oder neuer sein, sonst kann der Agent den Container nicht stoppen.',
        ];

        return [
            ...$version,
            sprintf("docker inspect --format '{{.HostConfig.RestartPolicy.Name}}' %s", $this->quote($this->stringValue($input->values, 'appContainer'))),
            '#    "always" startet den Container bei einem Neustart des Docker-Daemons auch während des Backups;'
            . ' "unless-stopped" oder "no" verwenden.',
        ];
    }

    /** @return list<string> */
    private function install(string $shortName, bool $pathsChanged): array
    {
        return [
            sprintf(
                'sudo install -o root -g root -m 0644 %s.yaml %s/%s.yaml',
                $shortName,
                self::POLICY_DIRECTORY,
                $shortName
            ),
            'sudo mucki-agent config validate --config /etc/mucki-agent/config.yaml',
            $pathsChanged ? 'sudo ./install.sh' : 'sudo systemctl reload mucki-agent',
        ];
    }

    /** @return list<string> */
    private function sources(SetupInput $input, ?string $dumpDirectory): array
    {
        $paths = [];
        foreach ($input->blueprint->folders as $folder) {
            $paths[] = $this->folderPath($input, $folder->key);
        }
        if ($dumpDirectory !== null) {
            $paths[] = $dumpDirectory;
        }

        return $paths;
    }

    private function folderPath(SetupInput $input, string $key): string
    {
        $folders = $input->values['folders'] ?? null;
        $path = is_array($folders) && is_array($folders[$key] ?? null) ? ($folders[$key]['path'] ?? null) : null;
        if (!is_string($path)) {
            throw new \LogicException(sprintf('Setup input has no path for folder "%s".', $key));
        }

        return $path;
    }

    /** @param array<string, mixed> $values */
    private function stringValue(array $values, string $key): string
    {
        $value = $values[$key] ?? null;
        if (!is_string($value)) {
            throw new \LogicException(sprintf('Setup input has no value "%s".', $key));
        }

        return $value;
    }

    /** @param array<string, mixed> $values */
    private function intValue(array $values, string $key): int
    {
        $value = $values[$key] ?? null;
        if (!is_int($value)) {
            throw new \LogicException(sprintf('Setup input has no integer value "%s".', $key));
        }

        return $value;
    }

    private function quote(string $value): string
    {
        if (preg_match('#^[A-Za-z0-9_/.,:@%+=-]+$#D', $value) === 1) {
            return $value;
        }

        return "'" . str_replace("'", "'\\''", $value) . "'";
    }
}
