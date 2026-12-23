<?php declare(strict_types=1);
/**
 * MuckiSafeAgentPlugin
 * @category SW6 Plugin
 * @package MuckiSafeAgent
 * @copyright Copyright (c) 2026 by Muckiware
 * @license MIT
 * @author Muckiware
 */

namespace MuckiSafeAgentPlugin\tests\Unit\Service\Action;

use MuckiSafeAgentPlugin\Service\Action\ActionDefinitionDecoder;
use MuckiSafeAgentPlugin\Service\Action\ActionDefinitionValidator;
use MuckiSafeAgentPlugin\Service\Action\ReadAccessDefinitionBuilder;
use MuckiSafeAgentPlugin\Service\Setup\SetupException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ReadAccessDefinitionBuilderTest extends TestCase
{
    public function testBuildsOnlyAclReadStepsThatPassTheDslValidator(): void
    {
        $json = (new ReadAccessDefinitionBuilder())->build([
            ['pathAlias' => 'app-data', 'principalAlias' => 'backup'],
            ['pathAlias' => 'app-media', 'principalAlias' => 'backup', 'relativePath' => 'uploads/2026', 'widenMode' => true],
            ['pathAlias' => 'app-logs', 'principalAlias' => 'backup', 'relativePath' => '', 'widenMode' => false],
        ]);

        self::assertSame([
            'version' => 1,
            'steps' => [
                ['primitive' => 'filesystem.acl.read', 'pathAlias' => 'app-data', 'principalAlias' => 'backup'],
                ['primitive' => 'filesystem.acl.read', 'pathAlias' => 'app-media', 'principalAlias' => 'backup', 'relativePath' => 'uploads/2026', 'widenMode' => true],
                ['primitive' => 'filesystem.acl.read', 'pathAlias' => 'app-logs', 'principalAlias' => 'backup'],
            ],
        ], json_decode($json, true, 16, JSON_THROW_ON_ERROR));
        (new ActionDefinitionValidator())->canonicalize((new ActionDefinitionDecoder())->decode($json));
    }

    public function testDuplicateGrantsBecomeOneStep(): void
    {
        $grant = ['pathAlias' => 'app-data', 'principalAlias' => 'backup'];

        $steps = json_decode((new ReadAccessDefinitionBuilder())->build([$grant, $grant]), true, 16, JSON_THROW_ON_ERROR)['steps'];

        self::assertCount(1, $steps);
    }

    /** @return iterable<string, array{mixed, list<string>}> */
    public static function invalidProvider(): iterable
    {
        yield 'no list' => [['pathAlias' => 'a', 'principalAlias' => 'b'], ['grants']];
        yield 'empty' => [[], ['grants']];
        yield 'missing' => [null, ['grants']];
        yield 'too many' => [array_fill(0, ReadAccessDefinitionBuilder::MAX_GRANTS + 1, ['pathAlias' => 'a', 'principalAlias' => 'b']), ['grants']];
        yield 'unknown key' => [[['pathAlias' => 'a', 'principalAlias' => 'b', 'dryRun' => true]], ['grants.0']];
        yield 'no array' => [['app-data'], ['grants.0']];
        yield 'bad aliases' => [[['pathAlias' => 'App_Data', 'principalAlias' => '']], ['grants.0.pathAlias', 'grants.0.principalAlias']];
        yield 'absolute relative path' => [[['pathAlias' => 'a', 'principalAlias' => 'b', 'relativePath' => '/etc']], ['grants.0.relativePath']];
        yield 'escaping relative path' => [[['pathAlias' => 'a', 'principalAlias' => 'b', 'relativePath' => 'x/../y']], ['grants.0.relativePath']];
        yield 'widenMode no bool' => [[['pathAlias' => 'a', 'principalAlias' => 'b', 'widenMode' => 'yes']], ['grants.0.widenMode']];
        yield 'second grant' => [[['pathAlias' => 'a', 'principalAlias' => 'b'], ['pathAlias' => 'a', 'principalAlias' => 'b c']], ['grants.1.principalAlias']];
    }

    /** @param list<string> $fields */
    #[DataProvider('invalidProvider')]
    public function testRejectsInvalidGrantsWithFieldPaths(mixed $grants, array $fields): void
    {
        try {
            (new ReadAccessDefinitionBuilder())->build($grants);
            self::fail('Expected SetupException.');
        } catch (SetupException $exception) {
            self::assertSame(SetupException::INVALID_VALUES, $exception->errorCode);
            self::assertSame($fields, $exception->fields);
        }
    }
}
