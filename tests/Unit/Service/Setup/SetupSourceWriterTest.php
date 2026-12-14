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

use MuckiSafeAgentPlugin\Service\Setup\BlueprintValidator;
use MuckiSafeAgentPlugin\Service\Setup\ReadMode;
use MuckiSafeAgentPlugin\Service\Setup\SetupInput;
use MuckiSafeAgentPlugin\Service\Setup\SetupSourceWriter;
use PHPUnit\Framework\TestCase;

/**
 * Task 9 (spec 5.3): the host paths a capability setup backs up through
 * /host: every blueprint folder (regardless of grantRead) plus an own dump
 * path, nested paths collapsed to the top path, sorted.
 */
final class SetupSourceWriterTest extends TestCase
{
    private const TEMPLATE_DIRECTORY = __DIR__ . '/../../../../src/Resources/setup-templates';

    public function testNestedSourcesCollapseToTopPath(): void
    {
        $input = self::databaseFolders(['data' => '/srv/a', 'b' => '/srv/a/b'], '/srv/a/dumps');

        self::assertSame(['/srv/a'], SetupSourceWriter::sourcePaths($input));
    }

    public function testOwnDumpPathOutsideFoldersIsSource(): void
    {
        $input = self::databaseFolders(['data' => '/srv/data'], '/srv/dumps');

        self::assertSame(['/srv/data', '/srv/dumps'], SetupSourceWriter::sourcePaths($input));
    }

    public function testSiblingWithCommonPrefixIsNotNested(): void
    {
        $input = self::databaseFolders(['data' => '/srv/ab', 'b' => '/srv/a'], '/srv/a/dumps');

        self::assertSame(['/srv/a', '/srv/ab'], SetupSourceWriter::sourcePaths($input));
    }

    public function testFoldersWithoutGrantReadAreSources(): void
    {
        $input = self::databaseFolders(['data' => '/srv/z', 'b' => '/srv/y'], '/srv/x', grantRead: false);

        self::assertSame(['/srv/x', '/srv/y', '/srv/z'], SetupSourceWriter::sourcePaths($input));
    }

    public function testDumpInsideFolderAddsNoSource(): void
    {
        $raw = self::rawBlueprint('immich');
        $folders = [];
        foreach ($raw['folders'] as $index => $folder) {
            $folders[$folder['key']] = ['path' => '/opt/immich/' . $index];
        }
        $input = new SetupInput((new BlueprintValidator())->validate($raw), ['dumpPath' => '/elsewhere', 'folders' => $folders], [], ReadMode::Capability);

        $expected = array_map(static fn (int $index): string => '/opt/immich/' . $index, array_keys($raw['folders']));
        self::assertSame($expected, SetupSourceWriter::sourcePaths($input));
    }

    /** @param array<string, string> $paths folder key => host path ("data" plus optional extra "b") */
    private static function databaseFolders(array $paths, string $dumpPath, bool $grantRead = true): SetupInput
    {
        $raw = self::rawBlueprint('database-folders');
        $raw['folders'][0]['grantRead'] = $grantRead;
        if (isset($paths['b'])) {
            $raw['folders'][] = ['key' => 'b', 'label' => 'B', 'recursive' => true, 'grantRead' => $grantRead, 'requiredRelativePaths' => [], 'largeTree' => false];
        }
        $folders = array_map(static fn (string $path): array => ['path' => $path], $paths);
        $values = ['dbContainer' => 'app-db', 'database' => 'app', 'dumpPath' => $dumpPath, 'folders' => $folders];

        return new SetupInput((new BlueprintValidator())->validate($raw), $values, [], ReadMode::Capability);
    }

    /** @return array<string, mixed> */
    private static function rawBlueprint(string $template): array
    {
        $file = (string) file_get_contents(self::TEMPLATE_DIRECTORY . '/' . $template . '.json');

        return json_decode($file, true, 64, JSON_THROW_ON_ERROR)['blueprint'];
    }
}
