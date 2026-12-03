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
namespace MuckiSafeAgentPlugin\Service\SystemBackup;

/**
 * Input of SystemBackupProvisioner::setup(). Unvalidated; the provisioner
 * checks every field.
 */
final readonly class SystemBackupSetupRequest
{
    public const MODE_NEW = 'new';
    public const MODE_TAKEOVER = 'takeover';
    public const MODE_LINK = 'link';

    public function __construct(
        public string $mode,
        public string $setKey,
        public string $hostPath,
        public ?string $repositoryPath,
        #[\SensitiveParameter] public ?string $password,
        #[\SensitiveParameter] public ?string $passwordRepeat,
        public ?string $restorePath,
        public ?string $linkRepositoryId,
    ) {
    }

    /**
     * Keeps the passwords out of var_dump()/print_r() output.
     *
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return [
            'mode' => $this->mode,
            'setKey' => $this->setKey,
            'hostPath' => $this->hostPath,
            'repositoryPath' => $this->repositoryPath,
            'restorePath' => $this->restorePath,
            'linkRepositoryId' => $this->linkRepositoryId,
        ];
    }
}
