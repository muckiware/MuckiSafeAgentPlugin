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

namespace MuckiSafeAgentPlugin\tests\Unit\Subscriber;

use Doctrine\DBAL\Connection;
use MuckiSafeAgentPlugin\Service\SystemBackup\SystemBackupWriteContext;
use MuckiSafeAgentPlugin\Subscriber\SystemBackupHostSourceGuardSubscriber;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Api\Context\AdminApiSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\DefinitionInstanceRegistry;
use Shopware\Core\Framework\DataAbstractionLayer\EntityDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\PrimaryKey;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\Required;
use Shopware\Core\Framework\DataAbstractionLayer\Field\IdField;
use Shopware\Core\Framework\DataAbstractionLayer\FieldCollection;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\InsertCommand;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\UpdateCommand;
use Shopware\Core\Framework\DataAbstractionLayer\Write\EntityExistence;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Validation\PreWriteValidationEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Write\WriteContext;
use Shopware\Core\Framework\Validation\WriteConstraintViolationException;
use Symfony\Component\DependencyInjection\Container;

final class SystemBackupHostSourceGuardSubscriberTest extends TestCase
{
    private string $repositoryId;

    protected function setUp(): void
    {
        $this->repositoryId = random_bytes(16);
    }

    public function testRejectsHostSourceForUnlinkedRepository(): void
    {
        $event = $this->event(Context::createDefaultContext(), ['/host/etc']);

        $this->subscriber([])->onPreWriteValidation($event);

        self::assertCount(1, $event->getExceptions()->getExceptions());
        $exception = $event->getExceptions()->getExceptions()[0];
        self::assertInstanceOf(WriteConstraintViolationException::class, $exception);
        $violation = $exception->getViolations()->get(0);
        self::assertSame(
            'MUWA_AGENT_HOST_SOURCE_FORBIDDEN: Backup paths below /host are reserved for the system backup or setups of MuckiSafe Agent.',
            $violation->getMessage()
        );
        self::assertSame('MUWA_AGENT_HOST_SOURCE_FORBIDDEN', $violation->getCode());
        self::assertSame('/backupPaths', $violation->getPropertyPath());
    }

    /** @return iterable<string, array{string}> */
    public static function hostPathVariants(): iterable
    {
        yield 'root of host' => ['/host'];
        yield 'dot dot' => ['/host/../host/etc'];
        yield 'double slash' => ['/host//etc'];
        yield 'relative' => ['host/etc'];
        yield 'filesystem root' => ['/'];
    }

    #[DataProvider('hostPathVariants')]
    public function testRejectsHostPathVariants(string $path): void
    {
        $event = $this->event(Context::createDefaultContext(), ['/var/www/html/files', $path]);

        $this->subscriber([])->onPreWriteValidation($event);

        self::assertCount(1, $event->getExceptions()->getExceptions());
    }

    public function testAllowsSimilarPrefix(): void
    {
        $event = $this->event(Context::createDefaultContext(), ['/hostfoo', '/var/host']);

        $this->subscriber([])->onPreWriteValidation($event);

        self::assertCount(0, $event->getExceptions()->getExceptions());
    }

    public function testAllowsHostSourceForLinkedRepository(): void
    {
        $event = $this->event(Context::createDefaultContext(), ['/host/etc']);

        $this->subscriber([$this->repositoryId])->onPreWriteValidation($event);

        self::assertCount(0, $event->getExceptions()->getExceptions());
    }

    public function testAllowsMarkedContext(): void
    {
        $context = Context::createDefaultContext();
        SystemBackupWriteContext::mark($context);
        $event = $this->event($context, ['/host/etc']);

        $this->subscriber([], 0)->onPreWriteValidation($event);

        self::assertCount(0, $event->getExceptions()->getExceptions());
    }

    public function testIgnoresOtherPaths(): void
    {
        $event = $this->event(Context::createDefaultContext(), ['/var/www/html/files']);

        $this->subscriber([], 0)->onPreWriteValidation($event);

        self::assertCount(0, $event->getExceptions()->getExceptions());
    }

    public function testIgnoresCommandsWithoutBackupPaths(): void
    {
        $event = $this->event(Context::createDefaultContext(), null);

        $this->subscriber([], 0)->onPreWriteValidation($event);

        self::assertCount(0, $event->getExceptions()->getExceptions());
    }

    public function testAppliesInSystemScope(): void
    {
        $context = Context::createDefaultContext()->scope(
            Context::SYSTEM_SCOPE,
            static fn (Context $c): Context => $c
        );
        $event = $this->event($context, ['/host/etc']);

        $this->subscriber([])->onPreWriteValidation($event);

        self::assertCount(1, $event->getExceptions()->getExceptions());
    }

    public function testAppliesForAdminApiSource(): void
    {
        $context = new Context(new AdminApiSource(null));
        $event = $this->event($context, ['/host/etc']);

        $this->subscriber([])->onPreWriteValidation($event);

        self::assertCount(1, $event->getExceptions()->getExceptions());
    }

    public function testUndecodablePayloadFailsClosed(): void
    {
        $event = $this->rawEvent(Context::createDefaultContext(), 'not json');

        $this->subscriber([])->onPreWriteValidation($event);

        self::assertCount(1, $event->getExceptions()->getExceptions());
    }

    public function testEntryWithoutBackupPathFailsClosed(): void
    {
        $event = $this->rawEvent(Context::createDefaultContext(), json_encode([['compress' => true]], JSON_THROW_ON_ERROR));

        $this->subscriber([])->onPreWriteValidation($event);

        self::assertCount(1, $event->getExceptions()->getExceptions());
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function forbiddenPathFieldValues(): iterable
    {
        foreach (['db_dump_path' => '/dbDumpPath', 'restore_path' => '/restorePath', 'repository_path' => '/repositoryPath'] as $field => $propertyPath) {
            yield $field . ' absolute host' => [$field, '/host/etc', $propertyPath];
            yield $field . ' filesystem root' => [$field, '/', $propertyPath];
            yield $field . ' relative dot dot' => [$field, '../../host', $propertyPath];
            yield $field . ' relative inner dot dot' => [$field, 'var/../../host', $propertyPath];
        }
        yield 'db_dump_path leading space' => ['db_dump_path', ' /host/etc', '/dbDumpPath'];
        yield 'db_dump_path leading tab' => ['db_dump_path', "\t/host/etc", '/dbDumpPath'];
        yield 'db_dump_path space root' => ['db_dump_path', ' /', '/dbDumpPath'];
        yield 'db_dump_path trailing newline' => ['db_dump_path', "/host/etc\n", '/dbDumpPath'];
        yield 'db_dump_path newline root' => ['db_dump_path', "\n/", '/dbDumpPath'];
        yield 'restore_path leading space' => ['restore_path', ' /host/etc', '/restorePath'];
        yield 'restore_path leading tab' => ['restore_path', "\t/host", '/restorePath'];
        yield 'repository_path leading space' => ['repository_path', '  /host/var', '/repositoryPath'];
        yield 'repository_path nul byte' => ['repository_path', "/var/x\0", '/repositoryPath'];
    }

    #[DataProvider('forbiddenPathFieldValues')]
    public function testRejectsPathFieldReachingHost(string $field, string $value, string $propertyPath): void
    {
        $event = $this->build(Context::createDefaultContext(), [$field => $value]);

        $this->subscriber([$this->repositoryId])->onPreWriteValidation($event);

        self::assertCount(1, $event->getExceptions()->getExceptions());
        $exception = $event->getExceptions()->getExceptions()[0];
        self::assertInstanceOf(WriteConstraintViolationException::class, $exception);
        $violation = $exception->getViolations()->get(0);
        self::assertSame('MUWA_AGENT_HOST_SOURCE_FORBIDDEN', $violation->getCode());
        self::assertSame($propertyPath, $violation->getPropertyPath());
        self::assertStringStartsWith('MUWA_AGENT_HOST_SOURCE_FORBIDDEN: ', (string) $violation->getMessage());
    }

    /** @return iterable<string, array{string, string|null}> */
    public static function allowedPathFieldValues(): iterable
    {
        foreach (['db_dump_path', 'restore_path', 'repository_path'] as $field) {
            yield $field . ' relative' => [$field, 'var/db/backup'];
            yield $field . ' empty' => [$field, ''];
            yield $field . ' null' => [$field, null];
            yield $field . ' absolute outside host' => [$field, '/var/backups/muckisafe/x'];
            yield $field . ' similar prefix' => [$field, '/hostfoo'];
        }
        yield 'db_dump_path padded relative' => ['db_dump_path', '  var/db/backup  '];
        yield 'db_dump_path blank' => ['db_dump_path', ' '];
        yield 'restore_path padded absolute outside host' => ['restore_path', ' /var/restores/x '];
        yield 'repository_path blank' => ['repository_path', '   '];
    }

    #[DataProvider('allowedPathFieldValues')]
    public function testAllowsPathFieldOutsideHost(string $field, ?string $value): void
    {
        $event = $this->build(Context::createDefaultContext(), [$field => $value]);

        $this->subscriber([], 0)->onPreWriteValidation($event);

        self::assertCount(0, $event->getExceptions()->getExceptions());
    }

    public function testMarkedContextDoesNotExemptPathFields(): void
    {
        $context = Context::createDefaultContext();
        SystemBackupWriteContext::mark($context);
        $event = $this->build($context, ['db_dump_path' => '/host/etc']);

        $this->subscriber([], 0)->onPreWriteValidation($event);

        self::assertCount(1, $event->getExceptions()->getExceptions());
    }

    public function testReportsBackupPathAndPathFieldViolationsTogether(): void
    {
        $payload = ['backup_paths' => json_encode([['backupPath' => '/host/etc']], JSON_THROW_ON_ERROR), 'restore_path' => '/host/tmp'];
        $event = $this->build(Context::createDefaultContext(), $payload);

        $this->subscriber([])->onPreWriteValidation($event);

        $exception = $event->getExceptions()->getExceptions()[0] ?? null;
        self::assertInstanceOf(WriteConstraintViolationException::class, $exception);
        $paths = array_map(static fn ($v): string => $v->getPropertyPath(), iterator_to_array($exception->getViolations()));
        self::assertSame(['/backupPaths', '/restorePath'], $paths);
    }

    public function testInsertWithLinkedIdRequiresMarker(): void
    {
        $event = $this->event(Context::createDefaultContext(), ['/host/etc'], true);

        $this->subscriber([$this->repositoryId], 0)->onPreWriteValidation($event);

        self::assertCount(1, $event->getExceptions()->getExceptions());
    }

    public function testMarkedInsertMayUseHostSource(): void
    {
        $context = Context::createDefaultContext();
        SystemBackupWriteContext::mark($context);
        $event = $this->event($context, ['/host/etc'], true);

        $this->subscriber([], 0)->onPreWriteValidation($event);

        self::assertCount(0, $event->getExceptions()->getExceptions());
    }

    public function testMarkedContextSurvivesScopeSwitch(): void
    {
        $context = Context::createDefaultContext();
        SystemBackupWriteContext::mark($context);

        self::assertTrue(SystemBackupWriteContext::isMarked($context));
        $context->scope(Context::SYSTEM_SCOPE, static function (Context $scoped): void {
            self::assertTrue(SystemBackupWriteContext::isMarked($scoped));
        });
        self::assertFalse(SystemBackupWriteContext::isMarked(Context::createDefaultContext()));
    }

    /** @return iterable<string, array{string}> */
    public static function remoteLocations(): iterable
    {
        yield 'sftp' => ['sftp'];
        yield 's3' => ['s3'];
    }

    #[DataProvider('remoteLocations')]
    public function testRemoteInsertMayUseHostLikeRepositoryPath(string $location): void
    {
        $event = $this->build(Context::createDefaultContext(), ['location_type' => $location, 'repository_path' => '/host/backups'], true);

        $this->subscriber([], 0)->onPreWriteValidation($event);

        self::assertCount(0, $event->getExceptions()->getExceptions());
    }

    public function testLocalInsertStillRejectsHostRepositoryPath(): void
    {
        $event = $this->build(Context::createDefaultContext(), ['location_type' => 'local', 'repository_path' => '/host/backups'], true);

        $this->subscriber([], 0)->onPreWriteValidation($event);

        self::assertCount(1, $event->getExceptions()->getExceptions());
    }

    public function testInsertWithoutLocationIsLocal(): void
    {
        $event = $this->build(Context::createDefaultContext(), ['repository_path' => '/host/backups'], true);

        $this->subscriber([], 0)->onPreWriteValidation($event);

        self::assertCount(1, $event->getExceptions()->getExceptions());
    }

    public function testUnknownLocationFailsClosed(): void
    {
        $event = $this->build(Context::createDefaultContext(), ['location_type' => 'ftp', 'repository_path' => '/host/backups'], true);

        $this->subscriber([], 0)->onPreWriteValidation($event);

        self::assertCount(1, $event->getExceptions()->getExceptions());
    }

    #[DataProvider('remoteLocations')]
    public function testUpdateReadsStoredLocationWhenPayloadHasNone(string $location): void
    {
        $event = $this->build(Context::createDefaultContext(), ['repository_path' => '/host/backups']);

        $this->subscriber([], 0, $location)->onPreWriteValidation($event);

        self::assertCount(0, $event->getExceptions()->getExceptions());
    }

    public function testUpdateOfLocalRepositoryStillRejectsHostRepositoryPath(): void
    {
        $event = $this->build(Context::createDefaultContext(), ['repository_path' => '/host/backups']);

        $this->subscriber([], 0, 'local')->onPreWriteValidation($event);

        self::assertCount(1, $event->getExceptions()->getExceptions());
    }

    public function testPayloadLocationWinsOverStoredLocation(): void
    {
        $event = $this->build(Context::createDefaultContext(), ['location_type' => 'local', 'repository_path' => '/host/backups']);

        $this->subscriber([], 0, 'sftp')->onPreWriteValidation($event);

        self::assertCount(1, $event->getExceptions()->getExceptions());
    }

    public function testSwitchToLocalOverStoredHostPathIsRejected(): void
    {
        $event = $this->build(Context::createDefaultContext(), ['location_type' => 'local']);

        $this->subscriber([], 0, 'sftp', '/host/backups')->onPreWriteValidation($event);

        $exception = $event->getExceptions()->getExceptions()[0] ?? null;
        self::assertInstanceOf(WriteConstraintViolationException::class, $exception);
        self::assertSame('/repositoryPath', $exception->getViolations()->get(0)->getPropertyPath());
    }

    public function testSwitchToS3KeepsStoredHostPathAllowed(): void
    {
        $event = $this->build(Context::createDefaultContext(), ['location_type' => 's3']);

        $this->subscriber([], 0, 'sftp', '/host/backups')->onPreWriteValidation($event);

        self::assertCount(0, $event->getExceptions()->getExceptions());
    }

    public function testSwitchToLocalOverHarmlessStoredPathIsAllowed(): void
    {
        $event = $this->build(Context::createDefaultContext(), ['location_type' => 'local']);

        $this->subscriber([], 0, 'sftp', '/var/backups/x')->onPreWriteValidation($event);

        self::assertCount(0, $event->getExceptions()->getExceptions());
    }

    /** @return iterable<string, array{string, string}> */
    public static function remoteLocationsWithOtherPathFields(): iterable
    {
        foreach (['sftp', 's3'] as $location) {
            yield $location . ' restore_path' => [$location, 'restore_path'];
            yield $location . ' db_dump_path' => [$location, 'db_dump_path'];
        }
    }

    #[DataProvider('remoteLocationsWithOtherPathFields')]
    public function testRestoreAndDumpPathStayForbiddenForRemoteLocations(string $location, string $field): void
    {
        $event = $this->build(Context::createDefaultContext(), ['location_type' => $location, $field => '/host/etc'], true);

        $this->subscriber([], 0)->onPreWriteValidation($event);

        self::assertCount(1, $event->getExceptions()->getExceptions());
    }

    /** @param list<string>|null $paths */
    private function event(Context $context, ?array $paths, bool $insert = false): PreWriteValidationEvent
    {
        $payload = $paths === null
            ? ['name' => 'x']
            : ['backup_paths' => json_encode(array_map(
                static fn (string $path): array => ['id' => 'a', 'isDefault' => false, 'backupPath' => $path, 'compress' => false, 'position' => 0],
                $paths
            ), JSON_THROW_ON_ERROR)];

        return $this->build($context, $payload, $insert);
    }

    private function rawEvent(Context $context, string $json): PreWriteValidationEvent
    {
        return $this->build($context, ['backup_paths' => $json]);
    }

    /** @param array<string, mixed> $payload */
    private function build(Context $context, array $payload, bool $insert = false): PreWriteValidationEvent
    {
        $definition = new class() extends EntityDefinition {
            public function getEntityName(): string
            {
                return 'muwa_backup_repository';
            }

            protected function defineFields(): FieldCollection
            {
                return new FieldCollection([(new IdField('id', 'id'))->addFlags(new PrimaryKey(), new Required())]);
            }
        };
        $definition->compile(new DefinitionInstanceRegistry(new Container(), [], []));
        $existence = new EntityExistence('muwa_backup_repository', [], !$insert, false, false, []);
        $command = $insert
            ? new InsertCommand($definition, $payload, ['id' => $this->repositoryId], $existence, '/0')
            : new UpdateCommand($definition, $payload, ['id' => $this->repositoryId], $existence, '/0');

        return new PreWriteValidationEvent(WriteContext::createFromContext($context), [$command]);
    }

    /** @param list<string> $linkedIds */
    private function subscriber(array $linkedIds, ?int $expectedQueries = null, ?string $storedLocation = null, ?string $storedPath = null): SystemBackupHostSourceGuardSubscriber
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchOne')->willReturnCallback(
            static fn (string $sql) => str_contains($sql, '`repository_path`') ? ($storedPath ?? false) : ($storedLocation ?? false)
        );
        $connection->expects($expectedQueries === null ? self::any() : self::exactly($expectedQueries))
            ->method('fetchFirstColumn')
            ->willReturn($linkedIds);

        return new SystemBackupHostSourceGuardSubscriber($connection);
    }
}
