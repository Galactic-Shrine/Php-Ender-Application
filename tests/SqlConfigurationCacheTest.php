<?php
declare(strict_types=1);
namespace GalacticShrine\Ender\Application\Tests;

use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Logging\Middleware;
use GalacticShrine\Ender\Application\{ConfigurationCache, ConfigurationLoader};
use GalacticShrine\Ender\DoctrineDbal\{ConnectionFactory, DocumentStore};
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;

final class ConfigurationQueryLog extends AbstractLogger
{
    public array $Queries = [];
    public function log($level, string|\Stringable $message, array $context = []): void
    {
        if (isset($context['sql'])) { $this->Queries[] = $context['sql']; }
    }
}
final class SqlConfigurationCacheTest extends TestCase
{
    public static function Backends(): array { return [['sqlite'], ['mysql']]; }
    #[DataProvider('Backends')]
    public function testWarmCacheReadsOnlyRevisionAndRejectsAnUnavailableAuthority(string $Backend): void
    {
        $Parameters = ['driver' => 'pdo_sqlite', 'memory' => true];
        if ($Backend === 'mysql') {
            $Database = getenv('ENDER_TEST_CONFIG_MYSQL_DATABASE');
            if (!$Database) { self::markTestSkipped('Isolated MySQL configuration database not configured.'); }
            if (!str_starts_with($Database, 'ender_test_')) { throw new \RuntimeException('MySQL cache tests require an isolated database.'); }
            $Parameters = ['driver' => 'pdo_mysql', 'host' => getenv('ENDER_TEST_CONFIG_MYSQL_HOST') ?: '127.0.0.1',
                'port' => (int)(getenv('ENDER_TEST_CONFIG_MYSQL_PORT') ?: '3306'), 'dbname' => $Database,
                'user' => getenv('ENDER_TEST_CONFIG_MYSQL_USER'), 'password' => getenv('ENDER_TEST_CONFIG_MYSQL_PASSWORD')];
        }
        $Root = sys_get_temp_dir() . '/ender-sql-cache-' . bin2hex(random_bytes(8));
        mkdir($Root, 0700);
        $Key = 'cache.' . bin2hex(random_bytes(8));
        $Log = new ConfigurationQueryLog();
        $Options = new Configuration();
        $Options->setMiddlewares([new Middleware($Log)]);
        $Database = ConnectionFactory::Create($Parameters, $Options);
        try {
            $Store = new DocumentStore($Database);
            $Store->InitializeSchema();
            $Data = ['schema' => 1, 'parameters' => ['long' => str_repeat('synthetic configuration ', 2000)],
                'modules' => [], 'services' => [], 'routes' => [], 'commands' => []];
            $Store->Save($Key, 0, $Data);
            $NewLoader = static fn () => new ConfigurationLoader($Root, 'test', new ConfigurationCache($Root . '/cache', $Key));
            $Log->Queries = [];
            self::assertSame($Data['parameters']['long'], $NewLoader()->Load($Store, $Key)->Get('long'));
            self::assertCount(2, $Log->Queries, 'Cold cache checks revision then fetches the complete snapshot.');
            $Log->Queries = [];
            for ($Index = 0; $Index < 20; $Index++) { self::assertSame($Data['parameters']['long'], $NewLoader()->Load($Store, $Key)->Get('long')); }
            self::assertCount(20, $Log->Queries);
            foreach ($Log->Queries as $Query) { self::assertSame('SELECT revision FROM ender_documents WHERE document_key = ?', $Query); }
            $Data['parameters']['long'] = 'updated';
            $Store->Save($Key, 1, $Data);
            $Log->Queries = [];
            self::assertSame('updated', $NewLoader()->Load($Store, $Key)->Get('long'));
            self::assertCount(2, $Log->Queries);
            // Deliberately break only this connection, not the shared test table or any other test key.
            $Native = $Database->getNativeConnection();
            $Native->beginTransaction();
            try {
                try { $NewLoader()->Load($Store, $Key); self::fail('Cache bypassed the authority transaction guard.'); }
                catch (\LogicException) { self::assertTrue($Native->inTransaction()); }
            } finally { $Native->rollBack(); }
        } finally {
            $Database->executeStatement('DELETE FROM ender_documents WHERE document_key = ?', [$Key]);
            $Database->close();
            foreach (glob($Root . '/cache/*') ?: [] as $Path) { unlink($Path); }
            if (is_dir($Root . '/cache')) { rmdir($Root . '/cache'); }
            rmdir($Root);
        }
    }
}
