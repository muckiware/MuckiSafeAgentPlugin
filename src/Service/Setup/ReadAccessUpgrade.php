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
use Psr\Log\LoggerInterface;
use Shopware\Core\Framework\Context;

use MuckiSafeAgentPlugin\Core\Defaults as PluginDefaults;

/**
 * Update protection (spec 5.6 Bestandsschutz): from 0.9.0 on the agent skips
 * objects whose visible mode `filesystem.acl.read` would change, unless the
 * step carries `widenMode: true`. Setups saved before 0.9.0 have no such
 * parameter, so the protection switches widenMode on for every folder of each
 * of them (also those that could read with the capability; they keep the old
 * behaviour until they are converted), puts them in mode `acl` and re-saves
 * them so their actions are rewritten.
 *
 * "Unprotected" = the stored options have no `widenMode` key; every save since
 * 0.9.0 normalizes that key, so the run is idempotent and needs no version
 * gate. It runs on postUpdate, on activate and via `muwa:agent:setup:protect`.
 * Each setup runs in its own transaction; a failing setup is logged, stays
 * unprotected and is retried on the next run.
 */
final class ReadAccessUpgrade
{
    private const UNPROTECTED = 'FROM `muwa_agent_setup` WHERE JSON_CONTAINS_PATH(`options`, \'one\', \'$.widenMode\') = 0';

    public function __construct(
        private readonly Connection $connection,
        private readonly SetupConfigurator $configurator,
        private readonly LoggerInterface $logger
    ) {
    }

    public function unprotectedCount(): int
    {
        return (int) $this->connection->fetchOne('SELECT COUNT(*) ' . self::UNPROTECTED);
    }

    /** @return int number of setups protected by this run */
    public function protectExistingSetups(Context $context): int
    {
        $protected = 0;
        foreach ($this->setups() as $id => $blueprint) {
            try {
                $this->configurator->resave($id, ['widenMode' => self::allFolders($blueprint)], ReadMode::Acl, $context);
                ++$protected;
            } catch (\Throwable $exception) {
                $this->logger->error(
                    sprintf('Update protection of setup %s failed: %s', $id, $exception->getMessage()),
                    PluginDefaults::DEFAULT_LOGGER_CONFIG
                );
            }
        }

        return $protected;
    }

    /** @return array<string, string> unprotected setup id => stored blueprint JSON */
    private function setups(): array
    {
        /** @var array<string, string> $setups */
        $setups = $this->connection->fetchAllKeyValue(
            'SELECT LOWER(HEX(`id`)), `blueprint` ' . self::UNPROTECTED . ' ORDER BY `created_at`, `id`'
        );

        return $setups;
    }

    /** @return array<string, bool> folder key => true */
    private static function allFolders(string $blueprint): array
    {
        $decoded = json_decode($blueprint, true, 512, JSON_THROW_ON_ERROR);
        $folders = is_array($decoded) && is_array($decoded['folders'] ?? null) ? $decoded['folders'] : [];
        $flags = [];
        foreach ($folders as $folder) {
            if (is_array($folder) && is_string($folder['key'] ?? null)) {
                $flags[$folder['key']] = true;
            }
        }

        return $flags;
    }
}
