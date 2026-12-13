<?php
declare(strict_types=1);
namespace GalacticShrine\Ender\Application\Tests;

use Doctrine\DBAL\Connection;
use GalacticShrine\Ender\Application\{Bootstrap, Configuration, ConfigurationMigrationCommand, DatabaseProfile, Kernel};
use GalacticShrine\Ender\Console\Output\BufferedOutput;
use GalacticShrine\Ender\DoctrineDbal\ConnectionFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DatabaseProfileTest extends TestCase
{
    private string $Root;
    private array $Environment;
    protected function setUp(): void
    {
        $this->Root = sys_get_temp_dir() . '/ender-profile-' . bin2hex(random_bytes(6)); mkdir($this->Root, 0700);
        $this->Environment = [$_SERVER, $_ENV];
        foreach (array_keys($_SERVER + $_ENV) as $Name) {
            if (str_starts_with($Name, 'ENDER_') || str_starts_with($Name, 'APP_DB') || str_starts_with($Name, 'DB_')) { unset($_SERVER[$Name], $_ENV[$Name]); }
        }
        $_SERVER['APP_ENV'] = 'test'; $_SERVER['ENDER_CONFIG_LAYOUT'] = 'tables';
        $_SERVER['ENDER_CONFIG_BACKEND'] = 'sqlite'; $_SERVER['ENDER_CONFIG_PATH'] = $this->Root . '/config.sqlite';
        $_SERVER['ENDER_CONFIG_KEY'] = 'profile.' . bin2hex(random_bytes(6));
    }
    protected function tearDown(): void
    {
        [$_SERVER, $_ENV] = $this->Environment; gc_collect_cycles();
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->Root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $File) {
            $File->isDir() ? rmdir($File->getPathname()) : unlink($File->getPathname());
        }
        rmdir($this->Root);
    }
    public static function Modes(): array { return [['sqlite', 'shared'], ['sqlite', 'separate'], ['mysql', 'shared'], ['mysql', 'separate']]; }
    private function Select(string $Backend, string $Mode): Bootstrap
    {
        $_SERVER['ENDER_CONFIG_BACKEND'] = $Backend;
        $_SERVER['ENDER_CONFIG_DATABASE_MODE'] = $Mode;
        if ($Backend === 'mysql') {
            $Db = getenv('ENDER_TEST_CONFIG_MYSQL_DATABASE'); $Business = getenv('ENDER_TEST_CONFIG_MYSQL_BUSINESS_DATABASE');
            if (!$Db || !$Business) { self::markTestSkipped('Disposable MySQL databases not configured.'); }
            if (!str_starts_with($Db, 'ender_test_') || !str_starts_with($Business, 'ender_test_')) { throw new \RuntimeException('Isolated test schemas required.'); }
            foreach (['HOST', 'PORT', 'USER', 'PASSWORD'] as $Field) {
                $_SERVER['DB_' . $Field] = $_SERVER['APP_DB_' . $Field] = getenv('ENDER_TEST_CONFIG_MYSQL_' . $Field);
            }
            $_SERVER['DB_NAME'] = $Db; $_SERVER['APP_DB_NAME'] = $Business;
        } else {
            $_SERVER['APP_DB_DRIVER'] = 'pdo_sqlite'; $_SERVER['APP_DB_PATH'] = $this->Root . '/business.sqlite';
        }
        return Bootstrap::FromDirectory($this->Root);
    }
    private function Document(): array
    {
        return ['schema' => 1, 'parameters' => ['framework' => ['name' => 'protected', 'locale' => 'en']], 'modules' => [], 'services' => [], 'commands' => [], 'routes' => []];
    }

    #[DataProvider('Modes')]
    public function testProtectedConnectionsAndTransactionIsolation(string $Backend, string $Mode): void
    {
        $Bootstrap = $this->Select($Backend, $Mode);
        $Store = $Bootstrap->Open(true); $Store->Initialize(); $Store->Store->Save($Bootstrap->Key, 0, $this->Document());
        $Kernel = new Kernel($this->Root);
        $Business = $Kernel->Services()->Get(Connection::class);
        $Table = 'business_' . bin2hex(random_bytes(5));
        try {
            self::assertSame($Mode === 'shared', $Bootstrap->ConnectionParameters() === $Business->getParams());
            self::assertSame($Bootstrap->Database->Parameters(), $Kernel->Services()->Get(Configuration::class)->Get('doctrine.connection'));
            $Business->executeStatement('CREATE TABLE ' . $Table . ' (id INTEGER PRIMARY KEY)');
            $Data = $this->Document(); $Data['parameters']['framework']['name'] = 'new';
            if ($Backend === 'sqlite' && $Mode === 'shared') {
                // SQLite serializes writers in one file: finish the business write before a config write.
                $Business->beginTransaction(); $Business->executeStatement('INSERT INTO ' . $Table . ' VALUES (1)'); $Business->rollBack();
                self::assertSame(2, $Store->Store->Save($Bootstrap->Key, 1, $Data));
            } else {
                $Business->beginTransaction(); $Business->executeStatement('INSERT INTO ' . $Table . ' VALUES (1)');
                self::assertSame(2, $Store->Store->Save($Bootstrap->Key, 1, $Data));
                $Business->rollBack();
            }
            self::assertSame(0, (int)$Business->fetchOne('SELECT COUNT(*) FROM ' . $Table));
            self::assertSame('new', $Store->Store->Load($Bootstrap->Key)['data']['parameters']['framework']['name']);
            $Kernel->Terminate();
            self::assertSame('new', (new Kernel($this->Root))->Services()->Get(Configuration::class)->Get('framework.name'));
            foreach (glob($this->Root . '/var/cache/test/configuration/*.json') ?: [] as $File) {
                self::assertStringNotContainsString('password', file_get_contents($File));
                self::assertStringNotContainsString('doctrine.connection', file_get_contents($File));
            }
        } finally {
            if ($Business->isTransactionActive()) { $Business->rollBack(); }
            $Business->executeStatement('DROP TABLE ' . $Table); $Business->close(); $Kernel->Terminate(); $Store->Close();
        }
    }

    public function testNewTablesDefaultToSharedWhileLegacyBootstrapRemainsUnchanged(): void
    {
        self::assertSame('shared', Bootstrap::FromDirectory($this->Root)->Database->Mode);
        unset($_SERVER['ENDER_CONFIG_LAYOUT']);
        $Legacy = Bootstrap::FromDirectory($this->Root);
        self::assertSame('documents', $Legacy->Layout); self::assertNull($Legacy->Database);
    }

    public function testContradictorySeparateTargetIsRejected(): void
    {
        $_SERVER['ENDER_CONFIG_DATABASE_MODE'] = 'separate'; $_SERVER['APP_DB_DRIVER'] = 'pdo_sqlite';
        $_SERVER['APP_DB_PATH'] = $_SERVER['ENDER_CONFIG_PATH'];
        $this->expectException(\InvalidArgumentException::class); Bootstrap::FromDirectory($this->Root);
    }

    public function testSeparateSqliteMemoryProfileIsEphemeralAndNeverStored(): void
    {
        $_SERVER['ENDER_CONFIG_DATABASE_MODE'] = 'separate';
        $_SERVER['APP_DB_DRIVER'] = 'pdo_sqlite'; $_SERVER['APP_DB_MEMORY'] = '1';
        $Bootstrap = Bootstrap::FromDirectory($this->Root);
        self::assertSame(['driver' => 'pdo_sqlite', 'memory' => true], $Bootstrap->Database->Parameters());
        $Storage = $Bootstrap->Open(true); $Storage->Initialize();
        $Storage->Store->Save($Bootstrap->Key, 0, $this->Document());
        $Kernel = new Kernel($this->Root);
        try {
            $Db = $Kernel->Services()->Get(Connection::class);
            $Db->executeStatement('CREATE TABLE ephemeral_probe (id INTEGER PRIMARY KEY)');
            $Db->executeStatement('INSERT INTO ephemeral_probe VALUES (1)');
            self::assertSame(1, (int)$Db->fetchOne('SELECT COUNT(*) FROM ephemeral_probe'));
            $Kernel->Terminate();
            self::assertSame([], $Kernel->Services()->Get(Connection::class)->createSchemaManager()->listTableNames());
            self::assertSame($this->Document(), $Storage->Store->Load($Bootstrap->Key)['data']);
            self::assertSame(1, $Storage->Store->Revision($Bootstrap->Key));
        } finally { $Kernel->Terminate(); $Storage->Close(); }
    }

    public static function InvalidMemoryProfiles(): array { return [['perhaps', ''], ['true', 'business.sqlite']]; }
    #[DataProvider('InvalidMemoryProfiles')]
    public function testInvalidSqliteMemoryProfileIsRejected(string $Memory, string $Path): void
    {
        $_SERVER['ENDER_CONFIG_DATABASE_MODE'] = 'separate'; $_SERVER['APP_DB_DRIVER'] = 'pdo_sqlite';
        $_SERVER['APP_DB_MEMORY'] = $Memory; $_SERVER['APP_DB_PATH'] = $Path;
        $this->expectException(\InvalidArgumentException::class); Bootstrap::FromDirectory($this->Root);
    }

    public static function Backends(): array { return [['sqlite'], ['json'], ['yaml']]; }
    #[DataProvider('Backends')]
    public function testStoredConnectionOverridesAreRejectedInEveryEnvironment(string $Backend): void
    {
        $Bootstrap = $this->Select('sqlite', 'separate');
        $_SERVER['ENDER_CONFIG_BACKEND'] = $Backend;
        if ($Backend !== 'sqlite') { $_SERVER['ENDER_CONFIG_PATH'] = $this->Root . '/files'; }
        $Bootstrap = Bootstrap::FromDirectory($this->Root); $Storage = $Bootstrap->Open(true); $Storage->Initialize();
        try {
            foreach (['base', 'prod'] as $Scope) {
                foreach (['parameter', 'service'] as $Kind) {
                    $Data = $this->Document(); $Target = &$Data;
                    if ($Scope === 'prod') { $Data['environments']['prod'] = []; $Target = &$Data['environments']['prod']; }
                    if ($Kind === 'parameter') { $Target['parameters']['doctrine']['connection'] = ['password' => 'forbidden']; }
                    else { $Target['services'][Connection::class] = ['factory' => [ConnectionFactory::class, 'Create'], 'arguments' => []]; }
                    unset($Target);
                    try { $Storage->Store->Save($Bootstrap->Key, 0, $Data); self::fail('Stored profile override accepted.'); }
                    catch (\InvalidArgumentException) { self::assertSame(0, $Storage->Store->Revision($Bootstrap->Key)); }
                }
            }
            self::assertSame(1, $Storage->Store->Save($Bootstrap->Key, 0, $this->Document()));
        } finally { $Storage->Close(); }
    }

    public function testMigrationIsReadOnlyByDefaultAndRetainsRevisionAndExport(): void
    {
        $Bootstrap = Bootstrap::FromDirectory($this->Root);
        $Db = ConnectionFactory::Create($Bootstrap->ConnectionParameters()); $Db->executeStatement('CREATE TABLE business (id INTEGER PRIMARY KEY)'); $Db->close();
        $Data = $this->Document(); $Data['parameters']['doctrine']['connection'] = $Bootstrap->Database->Parameters();
        $Data['services'][Connection::class] = ['factory' => [ConnectionFactory::class, 'Create'], 'arguments' => [['parameter' => 'doctrine.connection']]];
        $File = $this->Root . '/export.json'; file_put_contents($File, json_encode($Data, JSON_THROW_ON_ERROR)); $Hash = hash_file('sha256', $File);
        $Command = new ConfigurationMigrationCommand($this->Root); $Options = ['--file=' . $File, '--source-revision=7'];
        self::assertSame(0, $Command->Execute($Options, new BufferedOutput()));
        $Db = ConnectionFactory::Create($Bootstrap->ConnectionParameters()); self::assertSame(['business'], $Db->createSchemaManager()->listTableNames()); $Db->close();
        self::assertSame(0, $Command->Execute([...$Options, '--execute'], new BufferedOutput()));
        $Storage = $Bootstrap->Open();
        try {
            $Snapshot = $Storage->Store->Load($Bootstrap->Key);
            self::assertSame(7, $Snapshot['revision']);
            self::assertArrayNotHasKey('connection', $Snapshot['data']['parameters']['doctrine']);
            self::assertArrayNotHasKey(Connection::class, $Snapshot['data']['services']);
            self::assertSame($Hash, hash_file('sha256', $File));
        } finally { $Storage->Close(); }
        try { $Command->Execute([...$Options, '--execute'], new BufferedOutput()); self::fail('Migration overwrote an existing document.'); }
        catch (\GalacticShrine\Ender\Storage\Exception\StorageConflictException) { self::assertSame($Hash, hash_file('sha256', $File)); }
    }

    public function testConversionDoesNotSilentlyRetargetDataOrRemoveUnknownFactories(): void
    {
        $Profile = new DatabaseProfile('separate', ['driver' => 'pdo_sqlite', 'path' => 'business.sqlite']);
        $Data = $this->Document(); $Data['parameters']['doctrine']['connection'] = ['driver' => 'pdo_sqlite', 'path' => 'other.sqlite'];
        try { $Profile->Convert($Data, $this->Root, 'test'); self::fail('Target changed silently.'); }
        catch (\InvalidArgumentException) { self::assertSame('other.sqlite', $Data['parameters']['doctrine']['connection']['path']); }
        unset($Data['parameters']['doctrine']['connection']);
        $Data['services'][Connection::class] = ['factory' => ['ApplicationFactory', 'Create']];
        $this->expectException(\InvalidArgumentException::class); $Profile->Convert($Data, $this->Root, 'test');
    }
}
