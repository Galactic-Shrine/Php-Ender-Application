<?php
declare(strict_types=1);
namespace GalacticShrine\Ender\Application\Tests;

use Doctrine\DBAL\Configuration as DbalConfiguration;
use Doctrine\DBAL\Logging\Middleware;
use GalacticShrine\Ender\Application\{ConfigurationCache, ConfigurationComparison, ConfigurationDocument, ConfigurationLoader, ConfigurationSchema, SqlConfigurationStore};
use GalacticShrine\Ender\DoctrineDbal\{ConnectionFactory, DocumentStore};
use GalacticShrine\Ender\Storage\Exception\StorageConflictException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;

final class TableQueryLog extends AbstractLogger
{
    public array $Queries = [];
    public ?\Closure $AfterQuery = null;
    public function log($level, string|\Stringable $message, array $context = []): void
    {
        if (isset($context['sql'])) { $this->Queries[] = $context['sql']; ($this->AfterQuery ?? static fn () => null)($context['sql']); }
    }
}
final class SqlConfigurationStoreTest extends TestCase
{
    public static function Backends(): array { return [['sqlite'], ['mysql']]; }
    private function Parameters(string $Backend): array
    {
        if ($Backend === 'sqlite') { return ['driver' => 'pdo_sqlite', 'memory' => true]; }
        $Name = getenv('ENDER_TEST_CONFIG_MYSQL_DATABASE');
        if (!$Name) { self::markTestSkipped('Disposable MySQL configuration database not configured.'); }
        if (!str_starts_with($Name, 'ender_test_')) { throw new \RuntimeException('Only disposable configuration schemas are allowed.'); }
        return ['driver' => 'pdo_mysql', 'host' => getenv('ENDER_TEST_CONFIG_MYSQL_HOST'), 'port' => (int)getenv('ENDER_TEST_CONFIG_MYSQL_PORT'),
            'dbname' => $Name, 'user' => getenv('ENDER_TEST_CONFIG_MYSQL_USER'), 'password' => getenv('ENDER_TEST_CONFIG_MYSQL_PASSWORD')];
    }
    private function Schema(): ConfigurationSchema
    {
        return new ConfigurationSchema(['test_config' => ['nullable' => '?string', 'order' => 'int', 'ratio' => 'float', 'options' => 'json', 'text' => 'string', 'enabled' => 'bool']]);
    }
    private function Document(): array
    {
        return ['schema' => 1, 'parameters' => ['framework' => ['name' => 'synthetic', 'locale' => 'fr'], 'odyssey' => ['cache' => false],
            'test_config' => ['nullable' => null, 'order' => 20, 'ratio' => 1.0, 'options' => ['languages' => [['code' => 'fr', 'order' => 10], ['code' => 'en', 'order' => 20]], 'empty' => []], 'text' => "日本語\nFrançais", 'enabled' => false]],
            'modules' => ['TestModule' => ['all' => true, 'prod' => false], 'EmptyModule' => []],
            'services' => ['Service' => ['class' => 'stdClass', 'arguments' => [], 'shared' => false], 'Factory' => ['factory' => ['Class', 'Create']]],
            'commands' => ['second', 'first'], 'routes' => ['second' => ['path' => '/second', 'controller' => ['Service', 'Index']], 'attribute' => ['enabled' => false]],
            'environments' => ['test' => ['parameters' => ['test_config' => ['nullable' => 'test']], 'commands' => [], 'routes' => ['second' => ['enabled' => false]]], 'empty' => []],
            'recipes' => ['example/package' => ['version' => '1', 'configuration' => [], 'files' => []], 'scalar' => 'preserved', 'null' => null]];
    }
    private function Open(string $Backend, ?TableQueryLog $Log = null): array
    {
        $Options = new DbalConfiguration();
        if ($Log) { $Options->setMiddlewares([new Middleware($Log)]); }
        $Database = ConnectionFactory::Create($this->Parameters($Backend), $Options);
        $Store = new SqlConfigurationStore($Database, $this->Schema());
        $Store->InitializeSchema();
        return [$Database, $Store, 'tables.' . bin2hex(random_bytes(6))];
    }

    #[DataProvider('Backends')]
    public function testTypedRoundTripPreservesAllSectionsAndEnvironmentSemantics(string $Backend): void
    {
        [$Database, $Store, $Key] = $this->Open($Backend);
        try {
            $Data = $this->Document();
            self::assertSame(1, $Store->Save($Key, 0, $Data));
            $Read = $Store->Load($Key);
            self::assertTrue(ConfigurationComparison::Equivalent($Data, $Read['data']));
            self::assertSame(['second', 'attribute'], array_keys($Read['data']['routes']));
            self::assertSame([], ConfigurationDocument::Resolve($Read['data'], 'test')['commands']);
            self::assertFalse(ConfigurationDocument::Resolve($Read['data'], 'test')['routes']['second']['enabled']);
            self::assertNull($Read['data']['parameters']['test_config']['nullable']);
            self::assertSame(1.0, $Read['data']['parameters']['test_config']['ratio']);
            self::assertSame(20, $Read['data']['parameters']['test_config']['order']);
            self::assertFalse($Read['data']['parameters']['odyssey']['cache']);
            self::assertSame([], $Read['data']['environments']['empty']);
            $Columns = $Database->createSchemaManager()->listTableColumns('package_framework');
            self::assertArrayHasKey('name', $Columns);
            self::assertArrayHasKey('locale', $Columns);
            self::assertArrayNotHasKey('payload', $Columns);
            self::assertArrayNotHasKey('payload', $Database->createSchemaManager()->listTableColumns('ender_configuration'));
            $Structure = $Database->fetchOne('SELECT structure FROM ender_configuration WHERE document_key = ?', [$Key]);
            self::assertStringNotContainsString('synthetic', $Structure);
        } finally { $Database->close(); }
    }

    #[DataProvider('Backends')]
    public function testCasAtomicRollbackAndDocumentIsolation(string $Backend): void
    {
        $Log = new TableQueryLog();
        [$Database, $Store, $Key] = $this->Open($Backend, $Log);
        try {
            $Data = $this->Document();
            $Store->Save($Key, 0, $Data);
            $Store->Save($Key . '.other', 0, $Data);
            foreach ([0, 3] as $Wrong) {
                try { $Store->Save($Key, $Wrong, $Data); self::fail('Expected revision conflict.'); }
                catch (StorageConflictException) { self::assertSame(1, $Store->Revision($Key)); }
            }
            $Log->AfterQuery = static function (string $Sql): void {
                if (str_starts_with($Sql, 'INSERT INTO') && str_contains($Sql, 'package_routing')) { throw new \RuntimeException('Synthetic failure after earlier table writes.'); }
            };
            $Changed = $Data; $Changed['parameters']['framework']['name'] = 'changed';
            try { $Store->Save($Key, 1, $Changed); self::fail('Expected atomic rollback.'); }
            catch (\RuntimeException) { self::assertSame(1, $Store->Revision($Key)); }
            self::assertTrue(ConfigurationComparison::Equivalent($Data, $Store->Load($Key)['data']));
            $Log->AfterQuery = null;
            self::assertSame(2, $Store->Save($Key, 1, $Changed));
            self::assertTrue(ConfigurationComparison::Equivalent($Data, $Store->Load($Key . '.other')['data']));
            self::assertSame('changed', $Store->Load($Key)['data']['parameters']['framework']['name']);
        } finally { $Log->AfterQuery = null; $Database->close(); }
    }

    #[DataProvider('Backends')]
    public function testCacheRebuildInvalidationRemovalAndFailure(string $Backend): void
    {
        $Log = new TableQueryLog();
        [$Database, $Store, $Key] = $this->Open($Backend, $Log);
        $Root = sys_get_temp_dir() . '/ender-tables-' . bin2hex(random_bytes(6)); mkdir($Root, 0700);
        try {
            $Data = $this->Document(); $Store->Save($Key, 0, $Data);
            $Loader = static fn () => new ConfigurationLoader($Root, 'test', new ConfigurationCache($Root . '/cache', $Key));
            self::assertSame('synthetic', $Loader()->Load($Store, $Key)->Get('framework.name'));
            $Log->Queries = [];
            for ($I = 0; $I < 20; $I++) { self::assertSame('synthetic', $Loader()->Load($Store, $Key)->Get('framework.name')); }
            self::assertCount(20, $Log->Queries);
            self::assertSame(['SELECT revision FROM ender_configuration WHERE document_key = ?'], array_values(array_unique($Log->Queries)));
            $Data['parameters']['framework']['name'] = 'updated';
            $Store->Save($Key, 1, $Data);
            self::assertSame('updated', $Loader()->Load($Store, $Key)->Get('framework.name'));
            $File = glob($Root . '/cache/*.json')[0]; file_put_contents($File, 'broken');
            self::assertSame('updated', $Loader()->Load($Store, $Key)->Get('framework.name'));
            unlink($File);
            self::assertSame('updated', $Loader()->Load($Store, $Key)->Get('framework.name'));
            $Database->beginTransaction();
            try {
                try { $Loader()->Load($Store, $Key); self::fail('Cache must consult the authority.'); }
                catch (\LogicException) { self::assertTrue($Database->isTransactionActive()); }
            } finally { $Database->rollBack(); }
            $Database->executeStatement('DELETE FROM ender_configuration WHERE document_key = ?', [$Key]);
            try { $Loader()->Load($Store, $Key); self::fail('Deleted configuration cannot be served from cache.'); }
            catch (\RuntimeException $Error) { self::assertStringContainsString('missing', $Error->getMessage()); }
        } finally {
            $Database->close(); foreach (glob($Root . '/cache/*') ?: [] as $File) { unlink($File); }
            if (is_dir($Root . '/cache')) { rmdir($Root . '/cache'); } rmdir($Root);
        }
    }

    #[DataProvider('Backends')]
    public function testLegacyMigrationRetainsSourceAndRevision(string $Backend): void
    {
        [$Database, $Store, $Key] = $this->Open($Backend);
        try {
            $Legacy = new DocumentStore($Database); $Legacy->InitializeSchema();
            $Data = $this->Document(); $Legacy->Save($Key, 0, $Data); $Legacy->Save($Key, 1, $Data);
            $Snapshot = $Legacy->Load($Key);
            self::assertSame(2, $Store->ImportSnapshot($Key, $Snapshot['revision'], $Snapshot['data']));
            self::assertTrue(ConfigurationComparison::Equivalent($Snapshot, $Store->Load($Key)));
            self::assertSame($Snapshot, $Legacy->Load($Key));
            try { $Store->ImportSnapshot($Key, 2, $Data); self::fail('Migration must never overwrite.'); }
            catch (StorageConflictException) { self::assertSame(2, $Store->Revision($Key)); }
        } finally { $Database->close(); }
    }

    public function testUnknownPackagesTypesAndSqlIdentifiersAreRejectedBeforeWriting(): void
    {
        [$Database, $Store, $Key] = $this->Open('sqlite');
        try {
            foreach (['bad' => ['a' => true], 'framework' => ['name' => 42], 'test_config' => ['order' => '20'], 'framework; DROP TABLE user' => []] as $Package => $Values) {
                $Data = $this->Document(); $Data['parameters'][$Package] = $Values;
                try { $Store->Save($Key, 0, $Data); self::fail('Expected schema validation.'); }
                catch (\InvalidArgumentException) { self::assertSame(0, $Store->Revision($Key)); }
            }
            $this->expectException(\InvalidArgumentException::class);
            new ConfigurationSchema(['invalid;identifier' => ['name' => 'string']]);
        } finally { $Database->close(); }
    }

    public function testTableCollisionsAndSchemaChangesRequireExplicitMigration(): void
    {
        $Database = ConnectionFactory::Create(['driver' => 'pdo_sqlite', 'memory' => true]);
        try {
            $Database->executeStatement('CREATE TABLE package_framework (business TEXT)');
            $Store = new SqlConfigurationStore($Database);
            try { $Store->InitializeSchema(); self::fail('Business table must be preserved.'); }
            catch (\RuntimeException) { self::assertSame(['package_framework'], $Database->createSchemaManager()->listTableNames()); }
            $Database->executeStatement('DROP TABLE package_framework');
            $Store->InitializeSchema();
            $Expanded = new SqlConfigurationStore($Database, new ConfigurationSchema(['custom' => ['value' => 'string']]));
            self::assertArrayHasKey('package_custom', $Expanded->SchemaPlan());
            $Expanded->InitializeSchema();
            $Changed = new SqlConfigurationStore($Database, new ConfigurationSchema(['custom' => ['value' => 'int']]));
            $this->expectException(\RuntimeException::class);
            $Changed->InitializeSchema();
        } finally { $Database->close(); }
    }

    #[DataProvider('Backends')]
    public function testTwoIndependentWritersHaveExactlyOneWinner(string $Backend): void
    {
        $Parameters = $this->Parameters($Backend);
        $File = sys_get_temp_dir() . '/ender-cas-' . bin2hex(random_bytes(6)) . '.sqlite';
        if ($Backend === 'sqlite') { $Parameters = ['driver' => 'pdo_sqlite', 'path' => $File]; }
        $Database = ConnectionFactory::Create($Parameters); $Store = new SqlConfigurationStore($Database); $Store->InitializeSchema();
        $Key = 'race.' . bin2hex(random_bytes(6));
        $Data = ['schema' => 1, 'parameters' => ['framework' => ['name' => 'initial']], 'modules' => [], 'services' => [], 'commands' => [], 'routes' => []];
        $Store->Save($Key, 0, $Data);
        $Public = $Parameters; unset($Public['user'], $Public['password']);
        $Processes = []; $Channels = [];
        try {
            foreach (['one', 'two'] as $Name) {
                $Command = [PHP_BINARY, '-c', php_ini_loaded_file(), __DIR__ . '/Support/configuration-writer.php', dirname(__DIR__, 2) . '/Php-Ender-QualityAssurance/vendor/autoload.php', base64_encode(json_encode($Public, JSON_THROW_ON_ERROR)), $Key, $Name];
                $Process = proc_open($Command, [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $Pipes);
                self::assertIsResource($Process); $Processes[] = $Process; $Channels[] = $Pipes;
                self::assertSame("ready\n", fgets($Pipes[1]));
            }
            foreach ($Channels as $Pipes) { fwrite($Pipes[0], "go\n"); fclose($Pipes[0]); }
            $Results = [];
            foreach ($Channels as $Index => $Pipes) {
                $Results[] = trim(stream_get_contents($Pipes[1])); $Errors = stream_get_contents($Pipes[2]);
                fclose($Pipes[1]); fclose($Pipes[2]); self::assertSame(0, proc_close($Processes[$Index]), $Errors); unset($Processes[$Index]);
            }
            sort($Results); self::assertSame(['conflict', 'saved'], $Results);
            self::assertSame(2, $Store->Revision($Key));
            self::assertContains($Store->Load($Key)['data']['parameters']['framework']['name'], ['one', 'two']);
        } finally {
            foreach ($Processes as $Process) { proc_terminate($Process); proc_close($Process); }
            $Database->close(); if (is_file($File)) { unlink($File); }
        }
    }

    #[DataProvider('Backends')]
    public function testReadRetriesWhenAnotherConnectionCommitsBetweenTables(string $Backend): void
    {
        $Parameters = $this->Parameters($Backend); $File = sys_get_temp_dir() . '/ender-read-' . bin2hex(random_bytes(6)) . '.sqlite';
        if ($Backend === 'sqlite') { $Parameters = ['driver' => 'pdo_sqlite', 'path' => $File]; }
        $Log = new TableQueryLog(); $Options = new DbalConfiguration(); $Options->setMiddlewares([new Middleware($Log)]);
        $Database = ConnectionFactory::Create($Parameters, $Options); $Other = ConnectionFactory::Create($Parameters);
        $Store = new SqlConfigurationStore($Database, $this->Schema()); $Store->InitializeSchema();
        $Writer = new SqlConfigurationStore($Other, $this->Schema()); $Key = 'read.' . bin2hex(random_bytes(6));
        $Data = $this->Document(); $Store->Save($Key, 0, $Data);
        $Changed = $Data; $Changed['parameters']['framework']['name'] = 'concurrent'; $Changed['routes']['attribute']['enabled'] = true;
        try {
            $Log->AfterQuery = static function (string $Sql) use ($Log, $Writer, $Key, $Changed): void {
                if (str_starts_with($Sql, 'SELECT * FROM') && str_contains($Sql, 'package_routing')) {
                    $Log->AfterQuery = null; $Writer->Save($Key, 1, $Changed);
                }
            };
            $Snapshot = $Store->Load($Key);
            self::assertSame(2, $Snapshot['revision']); self::assertTrue(ConfigurationComparison::Equivalent($Changed, $Snapshot['data']));
        } finally { $Log->AfterQuery = null; $Database->close(); $Other->close(); if (is_file($File)) { unlink($File); } }
    }
}
