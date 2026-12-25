<?php

declare(strict_types=1);

namespace Tests\CrisperCode\Console\Command;

use CrisperCode\Console\Command\SchemaSyncCommand;
use CrisperCode\Console\EntityProvider\EntityProviderInterface;
use CrisperCode\Console\EntityProvider\FrameworkEntityProvider;
use CrisperCode\Entity\User;
use MeekroDB;
use PDO;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

class SchemaSyncCommandTest extends TestCase
{
    private MeekroDB $dbMock;

    protected function setUp(): void
    {
        $this->dbMock = $this->createMock(MeekroDB::class);
    }

    public function testCommandHasCorrectName(): void
    {
        $command = new SchemaSyncCommand($this->dbMock);

        $this->assertEquals('schema:sync', $command->getName());
    }

    public function testCommandHasCorrectDescription(): void
    {
        $command = new SchemaSyncCommand($this->dbMock);

        $this->assertEquals(
            'Synchronize database schema from entity definitions',
            $command->getDescription()
        );
    }

    public function testCommandHasDryRunOption(): void
    {
        $command = new SchemaSyncCommand($this->dbMock);
        $definition = $command->getDefinition();

        $this->assertTrue($definition->hasOption('dry-run'));
        $this->assertFalse($definition->getOption('dry-run')->acceptValue());
    }

    public function testCommandHasEntityOption(): void
    {
        $command = new SchemaSyncCommand($this->dbMock);
        $definition = $command->getDefinition();

        $this->assertTrue($definition->hasOption('entity'));
        $this->assertEquals('e', $definition->getOption('entity')->getShortcut());
        $this->assertTrue($definition->getOption('entity')->isArray());
    }

    public function testCommandHasSkipFrameworkOption(): void
    {
        $command = new SchemaSyncCommand($this->dbMock);
        $definition = $command->getDefinition();

        $this->assertTrue($definition->hasOption('skip-framework'));
        $this->assertFalse($definition->getOption('skip-framework')->acceptValue());
    }

    public function testAddEntityProviderReturnsFluentInterface(): void
    {
        $command = new SchemaSyncCommand($this->dbMock);
        $provider = $this->createMock(EntityProviderInterface::class);

        $result = $command->addEntityProvider($provider);

        $this->assertSame($command, $result);
    }

    public function testGetEntityProvidersIncludesFrameworkByDefault(): void
    {
        $command = new SchemaSyncCommand($this->dbMock);
        $providers = $command->getEntityProviders();

        $this->assertCount(1, $providers);
        $this->assertInstanceOf(FrameworkEntityProvider::class, $providers[0]);
    }

    public function testAddEntityProviderAddsToList(): void
    {
        $command = new SchemaSyncCommand($this->dbMock);
        $customProvider = $this->createMock(EntityProviderInterface::class);

        $command->addEntityProvider($customProvider);
        $providers = $command->getEntityProviders();

        $this->assertCount(2, $providers);
        $this->assertInstanceOf(FrameworkEntityProvider::class, $providers[0]);
        $this->assertSame($customProvider, $providers[1]);
    }

    public function testExecuteReturnsFailureOnDatabaseConnectionError(): void
    {
        $this->dbMock->method('query')
            ->willThrowException(new \Exception('Connection refused'));

        $command = new SchemaSyncCommand($this->dbMock);
        $tester = new CommandTester($command);

        $exitCode = $tester->execute([]);

        $this->assertEquals(1, $exitCode);
        $this->assertStringContainsString('Unable to connect to database', $tester->getDisplay());
    }

    public function testDryRunModeShowsNote(): void
    {
        // Mock successful connection but we'll let it fail on sync
        // since we can't easily mock SchemaManager internals
        $this->dbMock->method('query')
            ->willReturnCallback(function ($sql) {
                if ($sql === 'SELECT 1') {
                    return true;
                }
                throw new \Exception('Not implemented');
            });

        $command = new SchemaSyncCommand($this->dbMock);
        $tester = new CommandTester($command);

        // This will fail during sync, but we can check the dry-run note appeared
        $tester->execute(['--dry-run' => true]);

        $this->assertStringContainsString('DRY RUN mode', $tester->getDisplay());
    }

    public function testQuietModeSuppressesOutput(): void
    {
        $this->dbMock->method('query')
            ->willThrowException(new \Exception('Connection refused'));

        $command = new SchemaSyncCommand($this->dbMock);
        $tester = new CommandTester($command);

        $exitCode = $tester->execute([], ['verbosity' => 16]); // 16 = quiet

        // In quiet mode, output is suppressed but exit code reflects failure
        $this->assertEquals(1, $exitCode);
        // Output should be empty or minimal in quiet mode
        $display = $tester->getDisplay();
        $this->assertEmpty($display);
    }

    public function testFilterEntitiesByShortName(): void
    {
        // Create a mock provider that returns User
        $provider = $this->createMock(EntityProviderInterface::class);
        $provider->method('getEntities')->willReturn([User::class]);

        $command = new SchemaSyncCommand($this->dbMock);
        // Clear default providers by creating fresh command and only add our mock
        $reflection = new \ReflectionClass($command);
        $property = $reflection->getProperty('entityProviders');
        $property->setValue($command, [$provider]);

        // Mock DB to pass connection check but fail on actual sync
        $this->dbMock->method('query')
            ->willReturnCallback(function ($sql) {
                if ($sql === 'SELECT 1') {
                    return true;
                }
                throw new \Exception('Not implemented');
            });

        $tester = new CommandTester($command);
        $tester->execute(['--entity' => ['User'], '--dry-run' => true]);

        $display = $tester->getDisplay();
        $this->assertStringContainsString('User', $display);
    }

    public function testFilterEntitiesWarnsOnUnknown(): void
    {
        $this->dbMock->method('query')->willReturn(true);

        $command = new SchemaSyncCommand($this->dbMock);
        $tester = new CommandTester($command);

        $tester->execute(['--entity' => ['NonExistentEntity'], '--dry-run' => true]);

        $display = $tester->getDisplay();
        $this->assertStringContainsString("'NonExistentEntity' not found", $display);
    }

    public function testCommandHasListOption(): void
    {
        $command = new SchemaSyncCommand($this->dbMock);
        $definition = $command->getDefinition();

        $this->assertTrue($definition->hasOption('list'));
        $this->assertEquals('l', $definition->getOption('list')->getShortcut());
        $this->assertFalse($definition->getOption('list')->acceptValue());
    }

    public function testListOptionShowsRegisteredEntities(): void
    {
        $command = new SchemaSyncCommand($this->dbMock);
        $tester = new CommandTester($command);

        $exitCode = $tester->execute(['--list' => true]);

        $this->assertEquals(0, $exitCode);
        $display = $tester->getDisplay();
        $this->assertStringContainsString('Registered Entities', $display);
        $this->assertStringContainsString('FrameworkEntityProvider', $display);
        $this->assertStringContainsString('User', $display);
        $this->assertStringContainsString('Total:', $display);
    }

    public function testListOptionDoesNotRequireDatabaseConnection(): void
    {
        // Database will throw if queried - list should not need it
        $this->dbMock->method('query')
            ->willThrowException(new \Exception('Should not be called'));

        $command = new SchemaSyncCommand($this->dbMock);
        $tester = new CommandTester($command);

        $exitCode = $tester->execute(['--list' => true]);

        // Should succeed without hitting the database
        $this->assertEquals(0, $exitCode);
    }

    public function testListOptionWithSkipFramework(): void
    {
        $customProvider = $this->createMock(EntityProviderInterface::class);
        $customProvider->method('getEntities')->willReturn(['App\\Entity\\TestEntity']);

        $command = new SchemaSyncCommand($this->dbMock);
        $command->addEntityProvider($customProvider);

        $tester = new CommandTester($command);
        $exitCode = $tester->execute(['--list' => true, '--skip-framework' => true]);

        $this->assertEquals(0, $exitCode);
        $display = $tester->getDisplay();
        // Should not contain framework provider
        $this->assertStringNotContainsString('FrameworkEntityProvider', $display);
        // Should contain our custom entity
        $this->assertStringContainsString('TestEntity', $display);
    }

    public function testListOptionShowsEntityCount(): void
    {
        $command = new SchemaSyncCommand($this->dbMock);
        $tester = new CommandTester($command);

        $exitCode = $tester->execute(['--list' => true]);

        $this->assertEquals(0, $exitCode);
        $display = $tester->getDisplay();
        // FrameworkEntityProvider has 7 entities
        $this->assertStringContainsString('7 entities', $display);
        $this->assertStringContainsString('Total: 7', $display);
    }

    public function testCommandHasWithCacheTableOption(): void
    {
        $command = new SchemaSyncCommand($this->dbMock);
        $definition = $command->getDefinition();

        $this->assertTrue($definition->hasOption('with-cache-table'));
        $this->assertFalse($definition->getOption('with-cache-table')->acceptValue());
    }

    /**
     * Builds a command with no entities to sync on a mocked MySQL connection,
     * and records every statement sent to it.
     *
     * @param list<string> $queries Receives the executed statements.
     */
    private function cacheTableCommand(array &$queries, bool $failOnCreate = false): SchemaSyncCommand
    {
        $pdo = $this->createStub(PDO::class);
        $pdo->method('getAttribute')->willReturnMap([[PDO::ATTR_DRIVER_NAME, 'mysql']]);
        $db = $this->createMock(MeekroDB::class);
        $db->method('get')->willReturn($pdo);
        $db->method('query')
            ->willReturnCallback(function (string $sql) use (&$queries, $failOnCreate) {
                $queries[] = $sql;
                if ($failOnCreate && str_starts_with($sql, 'CREATE TABLE')) {
                    throw new \Exception('CREATE command denied');
                }
                return true;
            });

        $command = new SchemaSyncCommand($db);
        // Entity syncing is covered elsewhere; leave only the cache table step.
        $property = (new \ReflectionClass($command))->getProperty('entityProviders');
        $property->setValue($command, []);

        return $command;
    }

    /**
     * @param list<string> $queries
     * @return list<string>
     */
    private function cacheTableStatements(array $queries): array
    {
        return array_values(array_filter(
            $queries,
            static fn(string $sql): bool => str_starts_with($sql, 'CREATE TABLE IF NOT EXISTS `cache`')
        ));
    }

    public function testCacheTableIsCreatedByDefault(): void
    {
        $queries = [];
        $tester = new CommandTester($this->cacheTableCommand($queries));

        $exitCode = $tester->execute([]);

        $this->assertEquals(0, $exitCode);
        $this->assertCount(1, $this->cacheTableStatements($queries));
        $this->assertStringContainsString('cache table', $tester->getDisplay());
    }

    public function testCacheTableIsNotCreatedWithSkipFramework(): void
    {
        $queries = [];
        $tester = new CommandTester($this->cacheTableCommand($queries));

        $exitCode = $tester->execute(['--skip-framework' => true]);

        $this->assertEquals(0, $exitCode);
        $this->assertSame(['SELECT 1'], $queries);
    }

    public function testCacheTableIsCreatedWithSkipFrameworkAndWithCacheTable(): void
    {
        $queries = [];
        $tester = new CommandTester($this->cacheTableCommand($queries));

        $exitCode = $tester->execute(['--skip-framework' => true, '--with-cache-table' => true]);

        $this->assertEquals(0, $exitCode);
        $this->assertCount(1, $this->cacheTableStatements($queries));
    }

    public function testCacheTableIsNotCreatedWhenEntityFilterIsGiven(): void
    {
        $queries = [];
        $command = $this->cacheTableCommand($queries);
        $provider = $this->createStub(EntityProviderInterface::class);
        $provider->method('getEntities')->willReturn([User::class]);
        $command->addEntityProvider($provider);
        $tester = new CommandTester($command);

        // Quiet, because SchemaManager echoes its progress straight to stdout.
        $exitCode = $tester->execute(['--entity' => ['User']], ['verbosity' => 16]);

        $this->assertEquals(0, $exitCode);
        $this->assertContains('SELECT 1', $queries);
        $this->assertSame([], $this->cacheTableStatements($queries));
    }

    public function testCacheTableIsPrintedButNotCreatedOnDryRun(): void
    {
        $queries = [];
        $tester = new CommandTester($this->cacheTableCommand($queries));

        $exitCode = $tester->execute(['--dry-run' => true]);

        $this->assertEquals(0, $exitCode);
        $this->assertSame(['SELECT 1'], $queries);
        $display = $tester->getDisplay();
        $this->assertStringContainsString('[DRY RUN] Would create cache table', $display);
        $this->assertStringContainsString('CREATE TABLE IF NOT EXISTS `cache` (', $display);
        $this->assertStringContainsString('ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;', $display);
    }

    public function testCacheTableOutputIsSuppressedInQuietMode(): void
    {
        $queries = [];
        $tester = new CommandTester($this->cacheTableCommand($queries));

        $exitCode = $tester->execute([], ['verbosity' => 16]); // 16 = quiet

        $this->assertEquals(0, $exitCode);
        $this->assertCount(1, $this->cacheTableStatements($queries));
        $this->assertEmpty($tester->getDisplay());
    }

    public function testCommandFailsWhenCacheTableCannotBeCreated(): void
    {
        $queries = [];
        $tester = new CommandTester($this->cacheTableCommand($queries, failOnCreate: true));

        $exitCode = $tester->execute([]);

        $this->assertEquals(1, $exitCode);
        $display = $tester->getDisplay();
        $this->assertStringContainsString('Error creating cache table', $display);
        $this->assertStringContainsString('CREATE command denied', $display);
        $this->assertStringNotContainsString('Schema synchronization complete', $display);
    }
}
