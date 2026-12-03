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
 * Runs a callback in a fresh system-scope context owned by the caller. The
 * provisioning mark is only ever put on this fresh context, never on a
 * caller's or request context.
 */
final class SystemBackupScope
{
    /**
     * @param \Closure(Context): void $callback
     */
    public static function run(\Closure $callback, bool $markHostSourceWrite = false): void
    {
        $context = Context::createDefaultContext();
        if ($markHostSourceWrite) {
            SystemBackupWriteContext::mark($context);
        }
        $context->scope(Context::SYSTEM_SCOPE, $callback);
    }
}
