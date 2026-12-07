<?php
declare(strict_types=1);
namespace GalacticShrine\Ender\Application\Tests;

use GalacticShrine\Ender\Application\{Bootstrap, ConfigurationCache, ConfigurationLoader};
use GalacticShrine\Ender\Storage\{JsonStore, RevisionAwareStoreInterface};
use GalacticShrine\Ender\DoctrineDbal\{ConnectionFactory, DocumentStore};
use PHPUnit\Framework\TestCase;

final class CountingConfigurationStore implements RevisionAwareStoreInterface
{
    public int $Reads = 0;
    public int $Checks = 0;
    public int $Version = 1;
    public bool $Unavailable = false;
    public ?\Closure $DuringLoad = null;
    public function __construct(public array $Data) {}
    public function Revision(string $Key): int
    {
        $this->Checks++;
        if ($this->Unavailable) { throw new \RuntimeException('Authoritative store unavailable.'); }
        return $this->Version;
    }
    public function Load(string $Key): array
    {
        $this->Reads++;
        ($this->DuringLoad ?? static fn () => null)();
        return ['revision' => $this->Version, 'data' => $this->Data];
    }
    public function Save(string $Key, int $ExpectedRevision, array $Data): int
    {
        $this->Data = $Data;
        return ++$this->Version;
    }
}

final class ConfigurationCacheTest extends TestCase
{
    private string $Root;
    protected function setUp(): void
    {
        $this->Root = sys_get_temp_dir() . '/ender-configuration-cache-' . bin2hex(random_bytes(8));
        mkdir($this->Root, 0700);
    }
    protected function tearDown(): void
    {
        gc_collect_cycles();
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->Root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $File) {
            $File->isDir() ? rmdir($File->getPathname()) : unlink($File->getPathname());
        }
        rmdir($this->Root);
    }
    private function Document(): array
    {
        return ['schema' => 1, 'parameters' => ['value' => 'base', 'secret' => '%env(ENDER_CACHE_TEST_SECRET)%'],
            'modules' => [], 'services' => [], 'commands' => [], 'routes' => [],
            'environments' => ['test' => ['parameters' => ['value' => 'test']]]];
    }
    private function Loader(string $Environment = 'test', string $Identity = 'source-a'): ConfigurationLoader
    {
        return new ConfigurationLoader($this->Root, $Environment, new ConfigurationCache($this->Root . '/cache', $Environment . $Identity));
    }
    public function testFreshLoadersReusePreparedConfigurationAndInvalidateAfterSave(): void
    {
        $Store = new CountingConfigurationStore($this->Document());
        self::assertSame('test', $this->Loader()->Load($Store, 'app')->Get('value'));
        for ($Index = 0; $Index < 20; $Index++) { self::assertSame('test', $this->Loader()->Load($Store, 'app')->Get('value')); }
        self::assertSame(1, $Store->Reads);
        self::assertSame(21, $Store->Checks);
        $Data = $Store->Data;
        $Data['environments']['test']['parameters']['value'] = 'updated';
        $Store->Save('app', 1, $Data);
        self::assertSame('updated', $this->Loader()->Load($Store, 'app')->Get('value'));
        self::assertSame('updated', $this->Loader()->Load($Store, 'app')->Get('value'));
        self::assertSame(2, $Store->Reads);
        self::assertSame(23, $Store->Checks);
    }
    public function testEnvironmentSecretsAreResolvedOnUseAndNeverMaterializedInCache(): void
    {
        $Previous = $_SERVER['ENDER_CACHE_TEST_SECRET'] ?? null;
        try {
            $_SERVER['ENDER_CACHE_TEST_SECRET'] = 'synthetic-first-value';
            $Store = new CountingConfigurationStore($this->Document());
            self::assertSame('synthetic-first-value', $this->Loader()->Load($Store, 'app')->Get('secret'));
            $_SERVER['ENDER_CACHE_TEST_SECRET'] = 'synthetic-new-value';
            self::assertSame('synthetic-new-value', $this->Loader()->Load($Store, 'app')->Get('secret'));
            $Json = file_get_contents(glob($this->Root . '/cache/*.json')[0]);
            self::assertStringContainsString('%env(ENDER_CACHE_TEST_SECRET)%', $Json);
            self::assertStringNotContainsString('synthetic-first-value', $Json);
            self::assertStringNotContainsString('synthetic-new-value', $Json);
            self::assertSame(1, $Store->Reads);
        } finally {
            if ($Previous === null) { unset($_SERVER['ENDER_CACHE_TEST_SECRET']); } else { $_SERVER['ENDER_CACHE_TEST_SECRET'] = $Previous; }
        }
    }
    public function testUnavailableOrMissingStoreNeverFallsBackToCachedConfiguration(): void
    {
        $Store = new CountingConfigurationStore($this->Document());
        $this->Loader()->Load($Store, 'app');
        $Store->Unavailable = true;
        try { $this->Loader()->Load($Store, 'app'); self::fail('Outage served cached configuration.'); }
        catch (\RuntimeException $Error) { self::assertSame('Authoritative store unavailable.', $Error->getMessage()); }
        $Store->Unavailable = false;
        $Store->Version = 0;
        try { $this->Loader()->Load($Store, 'app'); self::fail('Missing source served cache.'); }
        catch (\RuntimeException $Error) { self::assertStringContainsString('configuration is missing', $Error->getMessage()); }
        self::assertSame(1, $Store->Reads);
    }
    public function testCorruptedRemovedOrUnwritableCacheIsRebuiltFromAuthority(): void
    {
        $Store = new CountingConfigurationStore($this->Document());
        $this->Loader()->Load($Store, 'app');
        $Path = glob($this->Root . '/cache/*.json')[0];
        file_put_contents($Path, '{invalid');
        self::assertSame('test', $this->Loader()->Load($Store, 'app')->Get('value'));
        $Entry = json_decode(file_get_contents($Path), true, flags: JSON_THROW_ON_ERROR);
        $Entry['definitions']['parameters']['value'] = 'corrupted';
        file_put_contents($Path, json_encode($Entry, JSON_THROW_ON_ERROR));
        self::assertSame('test', $this->Loader()->Load($Store, 'app')->Get('value'));
        unlink($Path);
        self::assertSame('test', $this->Loader()->Load($Store, 'app')->Get('value'));
        file_put_contents($this->Root . '/blocked', 'not a directory');
        $Loader = new ConfigurationLoader($this->Root, 'test', new ConfigurationCache($this->Root . '/blocked/cache', 'source'));
        self::assertSame('test', $Loader->Load($Store, 'app')->Get('value'));
        self::assertSame(5, $Store->Reads);
        self::assertSame([], glob($this->Root . '/cache/*.tmp'));
    }
    public function testSourceAndEnvironmentIsolationAndRacingRevision(): void
    {
        $Store = new CountingConfigurationStore($this->Document());
        self::assertSame('test', $this->Loader()->Load($Store, 'app')->Get('value'));
        self::assertSame('base', $this->Loader('prod')->Load($Store, 'app')->Get('value'));
        $Other = new CountingConfigurationStore($this->Document());
        $Other->Data['environments']['test']['parameters']['value'] = 'other database';
        self::assertSame('other database', $this->Loader(Identity: 'source-b')->Load($Other, 'app')->Get('value'));
        $Store->Version++;
        $Store->DuringLoad = static function () use ($Store): void {
            $Store->Version++;
            $Store->Data['environments']['test']['parameters']['value'] = 'racing update';
            $Store->DuringLoad = null;
        };
        self::assertSame('racing update', $this->Loader()->Load($Store, 'app')->Get('value'));
        self::assertSame('racing update', $this->Loader()->Load($Store, 'app')->Get('value'));
        self::assertSame(3, $Store->Reads);
    }
    public function testSqliteRevisionAndCacheTrackCommittedWritesFromAnotherConnection(): void
    {
        $Parameters = ['driver' => 'pdo_sqlite', 'path' => $this->Root . '/config.sqlite'];
        $Reader = ConnectionFactory::Create($Parameters);
        $Writer = ConnectionFactory::Create($Parameters);
        try {
            $Store = new DocumentStore($Reader);
            $Store->InitializeSchema();
            self::assertSame(0, $Store->Revision('app'));
            $Store->Save('app', 0, $this->Document());
            self::assertSame('test', $this->Loader()->Load($Store, 'app')->Get('value'));
            $Data = $this->Document();
            $Data['environments']['test']['parameters']['value'] = 'committed';
            (new DocumentStore($Writer))->Save('app', 1, $Data);
            self::assertSame(2, $Store->Revision('app'));
            self::assertSame('committed', $this->Loader()->Load($Store, 'app')->Get('value'));
            $Reader->executeStatement('DELETE FROM ender_documents WHERE document_key = ?', ['app']);
            self::assertSame(0, $Store->Revision('app'));
        } finally { $Reader->close(); $Writer->close(); }
    }
    public function testFileBackendAndDisabledCacheRemainCompatible(): void
    {
        $Store = new JsonStore($this->Root);
        $Store->Save('app', 0, $this->Document());
        self::assertSame('test', $this->Loader()->Load($Store, 'app')->Get('value'));
        self::assertDirectoryDoesNotExist($this->Root . '/cache');
        self::assertNull((new Bootstrap($this->Root, 'test', 'json', 'app'))->Cache());
        self::assertNull((new Bootstrap($this->Root, 'test', 'sqlite', 'app', CacheEnabled: false))->Cache());
        $Sql = new CountingConfigurationStore($this->Document());
        (new ConfigurationLoader($this->Root, 'test'))->Load($Sql, 'app');
        (new ConfigurationLoader($this->Root, 'test'))->Load($Sql, 'app');
        self::assertSame(2, $Sql->Reads);
        self::assertSame(0, $Sql->Checks);
    }
}
