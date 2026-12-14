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

/**
 * Regenerates the policy YAML of a stored setup (R15). The file is always
 * rendered with pathsChanged = true, so the host instructions in its header
 * describe the full install and are correct no matter what changed before.
 * The stored read mode is used, so the file matches the saved policy hash.
 */
final class SetupPolicyExporter
{
    public function __construct(
        private readonly Connection $connection,
        private readonly BlueprintValidator $blueprintValidator,
        private readonly SetupValuesValidator $valuesValidator,
        private readonly SetupPreview $preview
    ) {
    }

    /** @return array{shortName: string, yaml: string} */
    public function export(string $id): array
    {
        $row = preg_match('/^[0-9a-f]{32}$/D', $id) !== 1 ? false : $this->connection->fetchAssociative(
            'SELECT `name`, `short_name`, `blueprint`, `values`, `options`, `read_mode` FROM `muwa_agent_setup` WHERE `id` = UNHEX(:id)',
            ['id' => $id]
        );
        if ($row === false) {
            throw new SetupException(SetupException::SETUP_NOT_FOUND, 'The setup does not exist.');
        }
        $input = $this->valuesValidator->validate(
            $this->blueprintValidator->validate(self::decode($row['blueprint'])),
            self::decode($row['values']),
            self::decode($row['options']),
            ReadMode::tryFrom((string) $row['read_mode']) ?? ReadMode::Acl
        );
        $shortName = (string) $row['short_name'];
        $generated = $this->preview->generate($shortName, (string) $row['name'], $input, new \DateTimeImmutable(), true);

        return ['shortName' => $shortName, 'yaml' => $generated['yaml']];
    }

    /** @return array<mixed> */
    private static function decode(mixed $json): array
    {
        $decoded = json_decode((string) $json, true, 512, JSON_THROW_ON_ERROR);

        return is_array($decoded) ? $decoded : [];
    }
}
