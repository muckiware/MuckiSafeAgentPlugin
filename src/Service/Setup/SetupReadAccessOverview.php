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

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * Read state of the setups for the admin (spec 5.6a/5.8/5.9):
 * - per setup: mode, `convertible` (mode `acl`, but the resolver would pick
 *   `capability` today), the newest read gap report, `unprotected` (options
 *   without `widenMode` key, same definition as ReadAccessUpgrade) and
 *   `agentOutdated` (the bound agent reported capabilities without
 *   `filesystem.acl.revoke`, i.e. it is older than 0.9.0 and rejects the
 *   setup's `widenMode` steps; an agent never seen is not judged),
 * - for the system backup status: `capability` setups whose conditions are
 *   no longer met.
 *
 * Gap source: the newest finished job of the setup's `pre` phase action,
 * prepare action or gapCheck action that carries `filesystem.acl.read` step
 * reports; `skipped` is summed over those reports. Only `acl` setups have
 * gaps (a `capability` setup has no acl.read step, older reports are stale).
 */
final class SetupReadAccessOverview
{
    private const READ_PRIMITIVE = 'filesystem.acl.read';
    private const REVOKE_CAPABILITY = 'filesystem.acl.revoke';
    private const JOB_CANDIDATES = 5;
    /** Same page size as the admin setup list (Criteria(1, 100), sorted by name). */
    private const LIST_LIMIT = 100;

    public function __construct(
        private readonly Connection $connection,
        private readonly ReadModeResolver $resolver
    ) {
    }

    /**
     * The first LIST_LIMIT setups in the order of the admin list (name),
     * with the newest gaps of all `acl` setups loaded in one query.
     *
     * @return list<array{id: string, readMode: string, convertible: bool, gap: array{jobId: string, finishedAt: string, skipped: int, reports: list<array<mixed>>}|null, unprotected: bool, agentOutdated: bool}>
     */
    public function setups(): array
    {
        $rows = $this->rows(self::LIST_LIMIT);
        $aclActionIds = [];
        foreach ($rows as $row) {
            if (self::mode($row) === ReadMode::Acl) {
                $aclActionIds[(string) $row['id']] = self::gapActionIds($row);
            }
        }
        $gaps = $this->newestGaps($aclActionIds);

        return array_map(fn (array $row): array => [
            'id' => (string) $row['id'],
            'readMode' => self::mode($row)->value,
            'convertible' => self::mode($row) === ReadMode::Acl
                && $this->resolver->resolve(self::decode($row['values'])) === ReadMode::Capability,
            'gap' => $gaps[(string) $row['id']] ?? null,
            'unprotected' => !array_key_exists('widenMode', self::decode($row['options'])),
            'agentOutdated' => self::agentOutdated($row),
        ], $rows);
    }

    /** @return list<array{id: string, name: string, reasons: list<string>}> */
    public function capabilityWithoutCapability(): array
    {
        $result = [];
        foreach ($this->rows() as $row) {
            if ($row['read_mode'] !== ReadMode::Capability->value) {
                continue;
            }
            $reasons = $this->resolver->failedConditions(self::decode($row['values']));
            if ($reasons !== []) {
                $result[] = ['id' => (string) $row['id'], 'name' => (string) $row['name'], 'reasons' => $reasons];
            }
        }

        return $result;
    }

    /** @return list<array<string, mixed>> */
    private function rows(?int $limit = null): array
    {
        return $this->connection->fetchAllAssociative(
            'SELECT LOWER(HEX(`setup`.`id`)) AS `id`, `setup`.`name`, `read_mode`, `values`, `options`, `action_ids`, `maintenance_action_ids`, '
            . 'LOWER(HEX(`prepare_action_id`)) AS `prepare`, `host`.`capabilities` AS `host_capabilities`, `host`.`last_seen_at` AS `host_seen` '
            . 'FROM `muwa_agent_setup` AS `setup` LEFT JOIN `muwa_agent_host` AS `host` ON `host`.`id` = `setup`.`agent_host_id` '
            . 'ORDER BY `setup`.`name`, `setup`.`short_name`'
            . ($limit === null ? '' : ' LIMIT ' . $limit)
        );
    }

    /**
     * A bound agent that sent a heartbeat without `filesystem.acl.revoke`.
     *
     * @param array<string, mixed> $row
     */
    private static function agentOutdated(array $row): bool
    {
        if ($row['host_seen'] === null || $row['host_capabilities'] === null) {
            return false;
        }

        return !in_array(self::REVOKE_CAPABILITY, self::decode($row['host_capabilities']), true);
    }

    /** @param array<string, mixed> $row */
    private static function mode(array $row): ReadMode
    {
        return ReadMode::tryFrom((string) $row['read_mode']) ?? ReadMode::Acl;
    }

    /**
     * One query for all setups: the newest JOB_CANDIDATES finished jobs with
     * step reports per action; per setup the newest one with acl.read reports.
     *
     * @param array<string, list<string>> $actionIdsBySetup setup id => action ids
     * @return array<string, array{jobId: string, finishedAt: string, skipped: int, reports: list<array<mixed>>}> setup id => gap
     */
    private function newestGaps(array $actionIdsBySetup): array
    {
        $setupByAction = [];
        foreach ($actionIdsBySetup as $setupId => $actionIds) {
            foreach ($actionIds as $actionId) {
                $setupByAction[$actionId] = (string) $setupId;
            }
        }
        $gaps = [];
        foreach ($this->recentJobs(array_keys($setupByAction)) as $job) {
            $setupId = $setupByAction[(string) $job['action']] ?? null;
            $reports = self::readReports($job['step_reports']);
            if ($setupId !== null && !isset($gaps[$setupId]) && $reports !== []) {
                $gaps[$setupId] = self::gap($job, $reports);
            }
        }

        return $gaps;
    }

    /**
     * @param list<string> $actionIds
     * @return list<array<string, mixed>> newest first
     */
    private function recentJobs(array $actionIds): array
    {
        if ($actionIds === []) {
            return [];
        }

        return $this->connection->fetchAllAssociative(
            'SELECT `id`, `action`, `finished_at`, `step_reports` FROM ('
            . 'SELECT LOWER(HEX(`id`)) AS `id`, LOWER(HEX(`agent_action_id`)) AS `action`, `finished_at`, `step_reports`, '
            . 'ROW_NUMBER() OVER (PARTITION BY `agent_action_id` ORDER BY `finished_at` DESC, `id` DESC) AS `position` '
            . 'FROM `muwa_agent_job` WHERE `agent_action_id` IN (:ids) AND `step_reports` IS NOT NULL AND `finished_at` IS NOT NULL'
            . ') AS `ranked` WHERE `position` <= ' . self::JOB_CANDIDATES . ' ORDER BY `finished_at` DESC, `id` DESC',
            ['ids' => array_map(Uuid::fromHexToBytes(...), $actionIds)],
            ['ids' => ArrayParameterType::BINARY]
        );
    }

    /**
     * @param array<string, mixed> $job
     * @param list<array<mixed>> $reports
     * @return array{jobId: string, finishedAt: string, skipped: int, reports: list<array<mixed>>}
     */
    private static function gap(array $job, array $reports): array
    {
        return [
            'jobId' => (string) $job['id'],
            'finishedAt' => (new \DateTimeImmutable((string) $job['finished_at'], new \DateTimeZone('UTC')))->format(\DATE_ATOM),
            'skipped' => array_sum(array_map(static fn (array $report): int => (int) ($report['skipped'] ?? 0), $reports)),
            'reports' => $reports,
        ];
    }

    /** @return list<array<mixed>> the acl.read step reports of a job */
    private static function readReports(mixed $raw): array
    {
        $decoded = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($decoded)) {
            return [];
        }

        return array_values(array_filter(
            $decoded,
            static fn (mixed $report): bool => is_array($report) && ($report['primitive'] ?? null) === self::READ_PRIMITIVE
        ));
    }

    /**
     * Pre phase action, prepare action and gapCheck action of a setup.
     *
     * @param array<string, mixed> $row
     * @return list<string>
     */
    private static function gapActionIds(array $row): array
    {
        $ids = [
            self::decode($row['action_ids'])['pre'] ?? null,
            $row['prepare'],
            self::decode($row['maintenance_action_ids'])[MaintenancePurpose::GapCheck->value] ?? null,
        ];

        return array_values(array_filter(
            $ids,
            static fn (mixed $id): bool => is_string($id) && preg_match('/^[0-9a-f]{32}$/D', $id) === 1
        ));
    }

    /** @return array<mixed> */
    private static function decode(mixed $json): array
    {
        $decoded = is_string($json) ? json_decode($json, true) : null;

        return is_array($decoded) ? $decoded : [];
    }
}
