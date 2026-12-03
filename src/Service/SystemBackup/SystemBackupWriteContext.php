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

use Shopware\Core\Framework\Context;

/**
 * Marks a DAL context as "system backup provisioning". Only writes carrying
 * this state may give a Facility repository backup paths below /host. The
 * state is stored on the context object and survives Context::scope(), which
 * clones the context including its states.
 */
final class SystemBackupWriteContext
{
    public const STATE = 'muwa_agent.system_backup.provisioning';

    public static function mark(Context $context): void
    {
        $context->addState(self::STATE);
    }

    public static function isMarked(Context $context): bool
    {
        return $context->hasState(self::STATE);
    }
}
