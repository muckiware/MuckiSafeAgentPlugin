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

use Shopware\Core\Framework\Context;

/**
 * Marks a DAL context as "setup source write" (spec 5.3): a setup in read
 * mode `capability` gives its bound Facility repository backup paths below
 * /host. Only SetupSourceWriter sets the mark, and only on a fresh context it
 * owns (never on a caller's or request context). The state survives
 * Context::scope(), which clones the context including its states.
 */
final class SetupWriteContext
{
    public const STATE = 'muwa_agent.setup.source_write';

    public static function mark(Context $context): void
    {
        $context->addState(self::STATE);
    }

    public static function isMarked(Context $context): bool
    {
        return $context->hasState(self::STATE);
    }
}
