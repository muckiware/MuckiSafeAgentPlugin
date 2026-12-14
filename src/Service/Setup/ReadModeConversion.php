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

use Doctrine\DBAL\Connection;
use MuckiSafeAgentPlugin\Service\SystemBackup\HostPath;
use Shopware\Core\Framework\Context;

/**
 * "Auf Capability umstellen" (spec 5.9): the only way an `acl` setup becomes
 * `capability`. The preview names the unmet conditions and lists the bound
 * repository's foreign backup paths; a path equal to a source folder of the
 * setup (override convention `<path>:<path>:ro`) is preselected for
 * replacement by its `/host<path>` source. The conversion removes the
 * selected entries and re-saves the setup in mode `capability` (which writes
 * the /host sources) in one transaction. The update protection's widenMode
 * is dropped: it only has an effect in mode `acl` and must not come back
 * silently on a later fallback to `acl`.
 */
final class ReadModeConversion
{
    public function __construct(
        private readonly Connection $connection,
        private readonly SetupConfigurator $configurator,
        private readonly ReadModeResolver $readModes,
        private readonly SetupSourceWriter $sources
    ) {
    }

    /**
     * Without a target repository nothing is written: `repositoryPaths` and
     * `sources` are empty.
     *
     * @return array{possible: bool, reasons: list<string>, repositoryPaths: list<array{id: string, path: string, preselected: bool}>, sources: list<string>}
     */
    public function preview(string $setupId): array
    {
        $state = $this->configurator->sourceState($setupId);
        $reasons = $this->readModes->failedConditions($state['values']);
        $sources = $state['target'] === null ? [] : $state['sourcePaths'];

        return [
            'possible' => $reasons === [],
            'reasons' => $reasons,
            'repositoryPaths' => $this->repositoryPaths($state),
            'sources' => array_map(static fn (string $path): string => HostPath::toSource($path), $sources),
        ];
    }

    /**
     * @param list<string> $replaceEntryIds foreign entries of the bound repository to remove
     * @return array{id: string, actionIds: array<string, string>, hookIds: array<string, string>, preview: array{policy: array<string, mixed>, yaml: string, actions: array<string, PhaseAction>, instructions: list<array{title: string, commands: list<string>}>, policyHash: string}, pathsChanged: bool, readMode: string, readModeDowngraded: bool}
     * @throws SetupException conversion_not_possible (fields: failed conditions), invalid_values (replaceEntryIds)
     */
    public function convert(string $setupId, array $replaceEntryIds, Context $context): array
    {
        return $this->connection->transactional(function () use ($setupId, $replaceEntryIds, $context): array {
            $state = $this->configurator->sourceState($setupId);
            $reasons = $this->readModes->failedConditions($state['values']);
            if ($reasons !== []) {
                throw new SetupException(SetupException::CONVERSION_NOT_POSSIBLE, 'The setup cannot read with the capability.', $reasons);
            }
            $this->removeEntries($state, $replaceEntryIds);

            return $this->configurator->resave($setupId, ['widenMode' => []], ReadMode::Capability, $context);
        });
    }

    /**
     * @param array{target: array{facilityRepositoryId: string, agentHostId: string}|null, backupPathIds: list<string>, sourcePaths: list<string>} $state
     * @param list<string> $entryIds
     */
    private function removeEntries(array $state, array $entryIds): void
    {
        if ($entryIds === []) {
            return;
        }
        $known = array_column($this->repositoryPaths($state), 'id');
        if ($state['target'] === null || array_diff($entryIds, $known) !== []) {
            throw SetupException::invalidValues(['replaceEntryIds']);
        }
        $this->sources->remove($state['target']['facilityRepositoryId'], array_values(array_unique($entryIds)));
    }

    /**
     * Foreign entries of the bound repository (the setup's own /host entries
     * are rewritten anyway); empty without a target or repository.
     *
     * @param array{target: array{facilityRepositoryId: string, agentHostId: string}|null, backupPathIds: list<string>, sourcePaths: list<string>} $state
     * @return list<array{id: string, path: string, preselected: bool}>
     */
    private function repositoryPaths(array $state): array
    {
        $entries = $state['target'] === null ? null : $this->sources->entries($state['target']['facilityRepositoryId']);
        $paths = [];
        foreach ($entries ?? [] as $entry) {
            $id = (string) ($entry['id'] ?? '');
            if ($id === '' || in_array($id, $state['backupPathIds'], true)) {
                continue;
            }
            $path = (string) ($entry['backupPath'] ?? '');
            $paths[] = ['id' => $id, 'path' => $path, 'preselected' => self::isSourcePath($path, $state['sourcePaths'])];
        }

        return $paths;
    }

    /**
     * Compared after normalization (`/srv/data/` equals `/srv/data`); an
     * entry that is no valid absolute path never matches. Only exact matches
     * with the top-level source paths (SetupSourceWriter::sourcePaths, nested
     * paths already dropped) are preselected; an override entry for a
     * sub-folder of a source is not, the user decides about it.
     *
     * @param list<string> $sourcePaths normalized
     */
    private static function isSourcePath(string $path, array $sourcePaths): bool
    {
        try {
            return in_array(HostPath::normalize($path), $sourcePaths, true);
        } catch (\InvalidArgumentException) {
            return false;
        }
    }
}
