<?php declare(strict_types=1);
/**
 * MuckiSafeAgentPlugin
 * @category SW6 Plugin
 * @package MuckiSafeAgent
 * @copyright Copyright (c) 2026 by Muckiware
 * @license MIT
 * @author Muckiware
 */

namespace MuckiSafeAgentPlugin\tests\Unit\Service\Setup;

use MuckiSafeAgentPlugin\Service\Setup\ReadMode;
use MuckiSafeAgentPlugin\Service\Setup\ReadModeResolver;
use MuckiSafeAgentPlugin\tests\Support\HostEnvironmentFiles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Spec 5.1: capability only when all four conditions hold, otherwise acl. */
final class ReadModeResolverTest extends TestCase
{
    private ?HostEnvironmentFiles $files = null;

    protected function tearDown(): void
    {
        $this->files?->remove();
    }

    /** @return iterable<string, array{bool, bool, bool, bool, ReadMode}> */
    public static function conditions(): iterable
    {
        foreach ([true, false] as $sameHost) {
            foreach ([true, false] as $hostMounted) {
                foreach ([true, false] as $capability) {
                    foreach ([false, true] as $noNewPrivileges) {
                        $name = sprintf(
                            'sameHost=%d mounted=%d capBnd=%d noNewPrivs=%d',
                            (int) $sameHost,
                            (int) $hostMounted,
                            (int) $capability,
                            (int) $noNewPrivileges
                        );
                        $all = $sameHost && $hostMounted && $capability && !$noNewPrivileges;
                        yield $name => [$sameHost, $hostMounted, $capability, $noNewPrivileges, $all ? ReadMode::Capability : ReadMode::Acl];
                    }
                }
            }
        }
    }

    #[DataProvider('conditions')]
    public function testOnlyAllConditionsGiveCapability(
        bool $sameHost,
        bool $hostMounted,
        bool $capability,
        bool $noNewPrivileges,
        ReadMode $expected
    ): void {
        $this->files = HostEnvironmentFiles::create($hostMounted, $capability, $noNewPrivileges);

        $mode = (new ReadModeResolver($this->files->environment()))->resolve(['sameHost' => $sameHost]);

        self::assertSame($expected, $mode);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function notConfirmedSameHost(): iterable
    {
        yield 'missing' => [[]];
        yield 'string true' => [['sameHost' => 'true']];
        yield 'int 1' => [['sameHost' => 1]];
    }

    /** @param array<string, mixed> $values */
    #[DataProvider('notConfirmedSameHost')]
    public function testSameHostMustBeTrueBoolean(array $values): void
    {
        $this->files = HostEnvironmentFiles::capable();

        self::assertSame(ReadMode::Acl, (new ReadModeResolver($this->files->environment()))->resolve($values));
    }

    public function testFailedConditionsNamesEveryUnmetCondition(): void
    {
        $this->files = HostEnvironmentFiles::create(false, false, true);
        $resolver = new ReadModeResolver($this->files->environment());

        self::assertSame(['sameHost', 'hostMount', 'capability', 'noNewPrivileges'], $resolver->failedConditions([]));
        self::assertSame(['hostMount', 'capability', 'noNewPrivileges'], $resolver->failedConditions(['sameHost' => true]));
    }

    public function testNoFailedConditionsWhenCapable(): void
    {
        $this->files = HostEnvironmentFiles::capable();

        self::assertSame([], (new ReadModeResolver($this->files->environment()))->failedConditions(['sameHost' => true]));
    }
}
