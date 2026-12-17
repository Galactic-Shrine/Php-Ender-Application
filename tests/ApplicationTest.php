<?php
declare(strict_types=1);
namespace GalacticShrine\Ender\Application\Tests;

use GalacticShrine\Ender\Application\{ApiKernel, Bootstrap, Configuration, ConfigurationDocument, ConfigurationLoader, Kernel, ModuleInterface, WebKernel};
use GalacticShrine\Ender\Console\Output\BufferedOutput;
use GalacticShrine\Ender\DependencyInjection\Container;
use GalacticShrine\Ender\DoctrineDbal\ConnectionFactory;
use GalacticShrine\Ender\HttpFoundation\{Request, Response};
use GalacticShrine\Ender\Runtime\Runtime;
use GalacticShrine\Ender\Storage\Exception\StorageConflictException;
use GalacticShrine\Ender\TextManager\TextManager;
use GalacticShrine\Ender\WebAppBundle\WebApplication;
use GalacticShrine\Odyssey\Environment\Environment;
use GalacticShrine\Translation\Contracts\ExceptionMessages;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class StoredController
{
    public function __construct(private string $Greeting) {}
    public function Index(Request $Request, array $Parameters): Response { return new Response($this->Greeting . ' ' . $Parameters['name']); }
}
final class ControllerFactory
{
    public static function Create(string $Greeting): StoredController { return new StoredController($Greeting); }
}
final class FailingStoredModule implements ModuleInterface
{
    public static bool $Terminated = false;
    public function Register(Container $Services, Configuration $Configuration): void
    {
        $Services->Get(Runtime::class)->OnTerminate(static function (): void { self::$Terminated = true; });
        throw new \RuntimeException('private startup failure');
    }
}
abstract class AbstractStoredModule implements ModuleInterface {}

final class ConstructorStoredModule implements ModuleInterface
{
    public function __construct(string $Required) {}
    public function Register(Container $Services, Configuration $Configuration): void {}
}

final class ApplicationTest extends TestCase
{
    private string $Root;
    private array $Environment;
    private ?Bootstrap $Mysql = null;
    private const VARIABLES = ['APP_ENV', 'ENDER_CONFIG_BACKEND', 'ENDER_CONFIG_PATH', 'ENDER_CONFIG_KEY',
        'DB_HOST', 'DB_PORT', 'DB_NAME', 'DB_USER', 'DB_PASSWORD'];

    protected function setUp(): void
    {
        $this->Root = sys_get_temp_dir() . '/ender-stored-config-' . bin2hex(random_bytes(8));
        mkdir($this->Root, 0700);
        $this->Environment = [$_SERVER, $_ENV];
        foreach (self::VARIABLES as $Name) { unset($_SERVER[$Name], $_ENV[$Name]); }
        $_SERVER['APP_ENV'] = 'test';
        $_SERVER['ENDER_CONFIG_BACKEND'] = 'json';
        $_SERVER['ENDER_CONFIG_PATH'] = $this->Root . '/settings';
        $_SERVER['ENDER_CONFIG_KEY'] = 'application';
    }
    protected function tearDown(): void
    {
        if ($this->Mysql !== null) {
            $Connection = ConnectionFactory::Create($this->Mysql->ConnectionParameters());
            try { $Connection->executeStatement('DELETE FROM ender_documents WHERE document_key = ?', [$this->Mysql->Key]); }
            finally { $Connection->close(); }
        }
        [$_SERVER, $_ENV] = $this->Environment;
        // DBAL exception traces can retain PDO statements until cyclic garbage is collected.
        gc_collect_cycles();
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->Root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST) as $File) {
            $File->isDir() ? rmdir($File->getPathname()) : unlink($File->getPathname());
        }
        rmdir($this->Root);
    }

    public static function Backends(): array { return [['json'], ['sqlite'], ['yaml']]; }
    private function Select(string $Backend): Bootstrap
    {
        if ($Backend === 'yaml' && !extension_loaded('yaml')) { $this->markTestSkipped('Optional ext-yaml missing.'); }
        if ($Backend === 'sqlite' && !extension_loaded('pdo_sqlite')) { $this->markTestSkipped('Optional pdo_sqlite missing.'); }
        $_SERVER['ENDER_CONFIG_BACKEND'] = $Backend;
        $_SERVER['ENDER_CONFIG_PATH'] = $this->Root . ($Backend === 'sqlite' ? '/settings/config.sqlite' : '/settings');
        return Bootstrap::FromDirectory($this->Root);
    }
    private function Document(): array
    {
        return ['schema' => 1, 'parameters' => ['framework' => ['name' => 'Stored app', 'locales' => ['fr', 'en']], 'greeting' => 'base'],
            'modules' => [], 'services' => [StoredController::class => ['factory' => [ControllerFactory::class, 'Create'],
                'arguments' => [['parameter' => 'greeting']]]], 'commands' => [],
            'routes' => ['hello' => ['path' => '/hello/{name}', 'controller' => [StoredController::class, 'Index']]],
            'environments' => ['test' => ['parameters' => ['greeting' => 'Bonjour', 'framework' => ['locales' => ['fr']]]]]];
    }
    private function Seed(array $Document, string $RelativePath = 'initial.json'): string
    {
        $Path = $this->Root . '/' . $RelativePath;
        if (!is_dir(dirname($Path))) { mkdir(dirname($Path), 0700, true); }
        file_put_contents($Path, json_encode($Document, JSON_THROW_ON_ERROR));
        return $Path;
    }
    private function Console(array $Arguments): array
    {
        $Output = new BufferedOutput();
        $Code = (new Kernel($this->Root))->Console($Arguments, $Output);
        return [$Code, $Output->GetStdout(), $Output->GetStderr()];
    }
    private function Initialize(): void
    {
        self::assertSame(0, $this->Console(['config:init', '--file=' . $this->Seed($this->Document()), '--execute'])[0]);
        unlink($this->Root . '/initial.json');
    }

    public function testWebKernelDiscoversMixedCatalogsAndScopesOdysseyToTheRequest(): void
    {
        if (!extension_loaded('yaml') || !extension_loaded('intl')) {
            self::markTestSkipped('Requires optional extensions yaml and intl.');
        }
        $this->Select('json');
        $Document = $this->Document();
        $Document['parameters']['framework'] = [
            'locale' => 'en', 'locales' => ['en', 'fr', 'ja'], 'translation_fallback_locale' => 'fr',
            'translation_directories' => ['Translate', 'translations', '%project_dir%/overrides', 'missing'],
        ];
        $Document['parameters']['odyssey']['cache'] = true;
        unset($Document['environments']['test']['parameters']['framework']);
        self::assertSame(0, $this->Console(['config:init', '--file=' . $this->Seed($Document), '--execute'])[0]);
        mkdir($this->Root . '/translations');
        mkdir($this->Root . '/Translate');
        mkdir($this->Root . '/templates');
        mkdir($this->Root . '/overrides');
        file_put_contents($this->Root . '/translations/account.en.json', '{"greeting":"JSON","legacy":"JSON kept"}');
        file_put_contents($this->Root . '/translations/account.en.yaml', 'greeting: "YAML"');
        file_put_contents($this->Root . '/translations/account.en.yml', 'greeting: "Hello"');
        file_put_contents($this->Root . '/translations/account.ja.yml', <<<'YAML'
greeting: "こんにちは"
item: "{count, plural, other {# 件}}"
YAML);
        file_put_contents($this->Root . '/translations/account.fr.yaml', 'fallback: "Secours"');
        file_put_contents($this->Root . '/translations/http.ja.yaml', 'ender.http.not_found: "ページなし"');
        file_put_contents($this->Root . '/Translate/Message.en.json', '{"catalogue.label":"Message"}');
        file_put_contents($this->Root . '/Translate/Exception.en.json', '{"catalogue.label":"Exception"}');
        file_put_contents($this->Root . '/Translate/Console.en.json', '{"catalogue.label":"Console"}');
        file_put_contents($this->Root . '/Translate/LocaleName.en.json', '{"catalogue.label":"Locale name"}');
        file_put_contents($this->Root . '/Translate/News.en.json', '{"catalogue.label":"News"}');
        file_put_contents($this->Root . '/Translate/message.fr.json', '{"catalogue.label":"Message historique"}');
        file_put_contents($this->Root . '/overrides/account.ja.json', '{"greeting":"ようこそ {name}"}');
        file_put_contents($this->Root . '/templates/example.odyssey', <<<'ODYSSEY'
{{ 'greeting' | trans('account', params) }} | {{ 'item' | trans('account', params) }} | {{ 'fallback' | trans('account') }}
ODYSSEY);

        $Kernel = new WebKernel($this->Root);
        try {
            $Services = $Kernel->Services();
            $Web = $Services->Get(WebApplication::class);
            $Odyssey = $Services->Get(Environment::class);
            $Text = $Services->Get(TextManager::class);
            foreach (['messages' => 'Message', 'exceptions' => 'Exception', 'console' => 'Console',
                'locale-name' => 'Locale name', 'news' => 'News'] as $Domain => $Value) {
                self::assertSame($Value, $Text->Translate('catalogue.label', Locale: 'en', Domain: $Domain));
            }
            self::assertSame('Message historique', $Text->Translate('catalogue.label', Locale: 'fr', Domain: 'messages'));
            $Web->Router()->Add(['GET'], '/view', fn () => $Web->View('example.odyssey', ['params' => ['name' => '<Ada>', 'count' => 3]]));
            self::assertSame('JSON kept', $Text->Translate('legacy', Locale: 'en', Domain: 'account'));
            self::assertSame('Hello', $Text->Translate('greeting', Locale: 'en', Domain: 'account'));
            self::assertSame('ようこそ &lt;Ada&gt; | 3 件 | Secours', trim($Web->Handle(new Request('GET', '/view', Query: ['lang' => 'ja']))->Content));
            self::assertSame('Hello | item | Secours', trim($Web->Handle(new Request('GET', '/view', Query: ['lang' => 'xx']))->Content));
            self::assertSame('ページなし', $Web->Handle(new Request('GET', '/missing', Query: ['lang' => 'ja']))->Content);
            self::assertSame('Not Found', $Web->Handle(new Request('GET', '/missing'))->Content);
            self::assertSame('Hello', $Odyssey->RenderString("{{ 'greeting' | trans('account') }}"));
            self::assertSame('ようこそ &lt;Ada&gt; | 3 件 | Secours', trim($Kernel->Handle(new Request('GET', '/view', Query: ['lang' => 'ja']))->Content));
        } finally {
            $Kernel->Terminate();
        }
    }

    #[DataProvider('Backends')]
    public function testStoredParametersServicesRoutesAndEnvironmentAreAuthoritative(string $Backend): void
    {
        $Bootstrap = $this->Select($Backend);
        $this->Initialize();
        mkdir($this->Root . '/config', 0700);
        file_put_contents($this->Root . '/config/services.php', '<?php throw new \RuntimeException("Legacy file executed");');
        $Kernel = new ApiKernel($this->Root);
        self::assertSame('Bonjour Luna', $Kernel->Handle(new Request('GET', '/hello/Luna'))->Content);
        self::assertSame(404, $Kernel->Handle(new Request('GET', '/missing'))->StatusCode);
        self::assertSame(405, $Kernel->Handle(new Request('POST', '/hello/Luna'))->StatusCode);
        $Storage = $Bootstrap->Open();
        try {
            $Loader = new ConfigurationLoader($this->Root, 'test');
            $Settings = $Loader->Load($Storage->Store, $Bootstrap->Key);
            self::assertSame(['fr'], $Settings->Get('framework.locales'));
            $Snapshot = $Storage->Store->Load($Bootstrap->Key);
            $Updated = $Snapshot['data'];
            $Updated['environments']['test']['parameters']['greeting'] = 'Changed';
            $Updated['routes']['hello']['path'] = '/changed/{name}';
            $Storage->Store->Save($Bootstrap->Key, $Snapshot['revision'], $Updated);
        } finally { $Storage->Close(); }
        self::assertSame(404, $Kernel->Handle(new Request('GET', '/hello/Luna'))->StatusCode);
        self::assertSame('Changed Luna', $Kernel->Handle(new Request('GET', '/changed/Luna'))->Content);
    }

    #[DataProvider('Backends')]
    public function testExplicitImportPreservesRevisionAndRejectsStaleOrInvalidWrites(string $Backend): void
    {
        $Bootstrap = $this->Select($Backend);
        $this->Initialize();
        $Document = $this->Document();
        $Document['parameters']['framework']['name'] = 'Revised';
        $Path = $this->Seed($Document);
        self::assertSame(2, $this->Console(['config:import', '--file=' . $Path, '--expected-revision=1'])[0]);
        self::assertSame(0, $this->Console(['config:import', '--file=' . $Path, '--expected-revision=1', '--execute'])[0]);
        self::assertSame(1, $this->Console(['config:import', '--file=' . $Path, '--expected-revision=1', '--execute'])[0]);
        self::assertSame(1, $this->Console(['config:init', '--file=' . $Path, '--execute'])[0]);
        $Document['services']['invalid'] = ['class' => 'A', 'factory' => ['B', 'Make']];
        $this->Seed($Document);
        self::assertSame(1, $this->Console(['config:import', '--file=' . $Path, '--expected-revision=2', '--execute'])[0]);
        $Storage = $Bootstrap->Open();
        try { self::assertSame(2, $Storage->Store->Load($Bootstrap->Key)['revision']); }
        finally { $Storage->Close(); }
        self::assertStringContainsString('Revised', $this->Console(['about'])[1]);
    }

    public function testMissingStoreDoesNotFallBackToFilesOrCreateSqlite(): void
    {
        $Bootstrap = $this->Select('sqlite');
        $this->Seed($this->Document());
        mkdir($this->Root . '/config');
        file_put_contents($this->Root . '/config/services.php', '<?php file_put_contents(__DIR__."/executed", "yes");');
        $Response = (new ApiKernel($this->Root))->Handle(new Request('GET', '/hello/Luna'));
        self::assertSame(500, $Response->StatusCode);
        self::assertFileDoesNotExist($Bootstrap->Path);
        self::assertFileDoesNotExist($this->Root . '/config/executed');
        self::assertStringNotContainsString($this->Root, $Response->Content);
    }

    public static function InitialTemplateSelection(): array
    {
        return [
            'bootstrap model only' => [true, false, false, 'Bootstrap'],
            'legacy model only' => [false, true, false, 'Legacy'],
            'both models' => [true, true, false, 'Bootstrap'],
            'explicit path with both models' => [true, true, true, 'Explicit'],
        ];
    }

    #[DataProvider('InitialTemplateSelection')]
    public function testExplicitInitializationResolvesTheInitialTemplateInOrder(
        bool $New, bool $Legacy, bool $Explicit, string $Expected,
    ): void {
        $Bootstrap = $this->Select('json');
        $Models = [];
        $Paths = [
            'Bootstrap' => $New ? 'config/bootstrap/configuration.initial.json' : null,
            'Legacy' => $Legacy ? 'resources/configuration.initial.json' : null,
            'Explicit' => $Explicit ? 'custom/configuration.json' : null,
        ];
        foreach (array_filter($Paths) as $Name => $Path) {
            $Document = $this->Document();
            $Document['environments']['test']['parameters']['greeting'] = $Name;
            $File = $this->Seed($Document, $Path);
            $Models[$File] = file_get_contents($File);
        }
        $Kernel = new ApiKernel($this->Root);
        self::assertSame(500, $Kernel->Handle(new Request('GET', '/hello/Luna'))->StatusCode);
        self::assertDirectoryDoesNotExist($Bootstrap->Path);

        $Arguments = ['config:init', '--execute'];
        if ($Explicit) { $Arguments[] = '--file=' . $this->Root . '/' . $Paths['Explicit']; }
        self::assertSame(0, $this->Console($Arguments)[0]);
        self::assertSame($Expected . ' Luna', $Kernel->Handle(new Request('GET', '/hello/Luna'))->Content);
        $Storage = $Bootstrap->Open();
        try {
            $Snapshot = $Storage->Store->Load($Bootstrap->Key);
            self::assertSame(1, $Snapshot['revision']);
            foreach ($Models as $Path => $Original) {
                self::assertSame($Original, file_get_contents($Path));
            }

            $Active = $Snapshot['data'];
            $Active['environments']['test']['parameters']['greeting'] = 'Customized';
            $Revision = $Storage->Store->Save($Bootstrap->Key, 1, $Active);
            self::assertSame(1, $this->Console($Arguments)[0]);
            self::assertSame('Customized Luna', $Kernel->Handle(new Request('GET', '/hello/Luna'))->Content);
            self::assertSame(['revision' => $Revision, 'data' => $Active], $Storage->Store->Load($Bootstrap->Key));
        } finally { $Storage->Close(); }
    }

    public function testInvalidInitialTemplateDoesNotFallBackOrCreateStorage(): void
    {
        $Bootstrap = $this->Select('json');
        $this->Seed($this->Document(), 'resources/configuration.initial.json');
        $Preferred = $this->Seed($this->Document(), 'config/bootstrap/configuration.initial.json');
        self::assertSame(1, $this->Console(['config:init', '--file=' . $this->Root . '/absent.json', '--execute'])[0]);
        self::assertSame(2, $this->Console(['config:init', '--file=', '--execute'])[0]);
        file_put_contents($Preferred, '{invalid');
        self::assertSame(1, $this->Console(['config:init', '--execute'])[0]);
        self::assertDirectoryDoesNotExist($Bootstrap->Path);
    }

    public function testMysqlStoresAndReloadsCompleteConfiguration(): void
    {
        if (!getenv('ENDER_TEST_CONFIG_MYSQL_HOST')) { $this->markTestSkipped('Dedicated MySQL configuration test schema not supplied.'); }
        $Database = getenv('ENDER_TEST_CONFIG_MYSQL_DATABASE');
        if (!is_string($Database) || preg_match('/\Aender_test_[a-z0-9_]+\z/', $Database) !== 1) {
            throw new \RuntimeException('Use a dedicated ender_test_* configuration schema.');
        }
        $_SERVER['ENDER_CONFIG_BACKEND'] = 'mysql';
        $_SERVER['ENDER_CONFIG_KEY'] = 'test.config.' . bin2hex(random_bytes(8));
        foreach (['HOST', 'PORT', 'USER', 'PASSWORD'] as $Part) {
            $_SERVER['DB_' . $Part] = getenv('ENDER_TEST_CONFIG_MYSQL_' . $Part) ?: ($Part === 'PORT' ? '3306' : '');
        }
        $_SERVER['DB_NAME'] = $Database;
        $this->Mysql = Bootstrap::FromDirectory($this->Root);
        $Document = $this->Document();
        $Document['parameters']['database'] = '%bootstrap.connection%';
        self::assertSame(0, $this->Console(['config:init', '--file=' . $this->Seed($Document), '--execute'])[0]);
        unlink($this->Root . '/initial.json');
        self::assertSame('Bonjour Luna', (new ApiKernel($this->Root))->Handle(new Request('GET', '/hello/Luna'))->Content);
        $Storage = $this->Mysql->Open();
        try {
            $Snapshot = $Storage->Store->Load($this->Mysql->Key);
            self::assertSame($Database, $Snapshot['data']['parameters']['database']['dbname']);
            $Storage->Store->Save($this->Mysql->Key, 1, $Snapshot['data']);
            $this->expectException(StorageConflictException::class);
            $Storage->Store->Save($this->Mysql->Key, 1, $Snapshot['data']);
        } finally { $Storage->Close(); }
    }

    public function testHelpAndMissingExecutionFlagDoNotOpenTheStore(): void
    {
        $_SERVER['ENDER_CONFIG_BACKEND'] = 'unsupported';
        self::assertSame(0, $this->Console(['help', 'config:init'])[0]);
        self::assertSame(2, $this->Console(['config:init', '--file=missing.json'])[0]);
        self::assertDirectoryDoesNotExist($this->Root . '/settings');
    }

    public function testExportIsRawAndDoesNotOverwriteDestination(): void
    {
        $this->Initialize();
        $Path = $this->Root . '/export.json';
        self::assertSame(0, $this->Console(['config:export', '--file=' . $Path])[0]);
        self::assertSame($this->Document(), json_decode(file_get_contents($Path), true, flags: JSON_THROW_ON_ERROR));
        $Before = file_get_contents($Path);
        // fopen's expected warning is captured here; a failed export never truncates the destination.
        set_error_handler(static fn () => true);
        try { self::assertSame(1, $this->Console(['config:export', '--file=' . $Path])[0]); }
        finally { restore_error_handler(); }
        self::assertSame($Before, file_get_contents($Path));
    }

    public function testStoredModuleActivationAndFailureReleaseTheRuntime(): void
    {
        $Document = $this->Document();
        $Document['modules'][FailingStoredModule::class] = ['all' => true, 'test' => false];
        self::assertSame(0, $this->Console(['config:init', '--file=' . $this->Seed($Document), '--execute'])[0]);
        self::assertSame(0, $this->Console(['about'])[0]);
        $Document['modules'][FailingStoredModule::class]['test'] = true;
        self::assertSame(0, $this->Console(['config:import', '--file=' . $this->Seed($Document), '--expected-revision=1', '--execute'])[0]);
        FailingStoredModule::$Terminated = false;
        $Response = (new ApiKernel($this->Root))->Handle(new Request('GET', '/hello/Luna'));
        self::assertSame(500, $Response->StatusCode);
        self::assertTrue(FailingStoredModule::$Terminated);
        self::assertStringNotContainsString('private startup failure', $Response->Content);
    }

    public static function InvalidModuleClasses(): array
    {
        return [
            'package absent' => ['Fixture\\AbsentModule'],
            'wrong contract' => [\stdClass::class],
            'abstract' => [AbstractStoredModule::class],
            'required argument' => [ConstructorStoredModule::class],
        ];
    }

    #[DataProvider('InvalidModuleClasses')]
    public function testOnlyActiveModulesNeedAnInstalledNoArgumentImplementation(string $Class): void
    {
        $Bootstrap = $this->Select('json');
        $Document = $this->Document();
        $Document['modules'][$Class] = ['all' => true, 'test' => false];
        $Storage = $Bootstrap->Open(true);
        try {
            $Storage->Initialize();
            $Storage->Store->Save($Bootstrap->Key, 0, $Document);
            $Kernel = new WebKernel($this->Root);
            self::assertSame(200, $Kernel->Handle(new Request('GET', '/hello/Luna'))->StatusCode);

            $Document['environments']['test']['modules'][$Class] = ['test' => true];
            $Storage->Store->Save($Bootstrap->Key, 1, $Document);
            try {
                $Kernel->Boot();
                self::fail('An invalid active module was accepted.');
            } catch (\UnexpectedValueException $Error) {
                self::assertSame('ender.config.module_incompatible', ExceptionMessages::FindAttached($Error)?->Key);
                self::assertStringContainsString($Class, $Error->getMessage());
            } finally { $Kernel->Terminate(); }

            $Response = $Kernel->Handle(new Request('GET', '/hello/Luna'));
            self::assertSame(500, $Response->StatusCode);
            self::assertSame('Application startup failed.', $Response->Content);
        } finally { $Storage->Close(); }
    }

    public function testModuleActivationValuesMustBeBooleans(): void
    {
        $Document = $this->Document();
        $Document['modules'][FailingStoredModule::class] = ['test' => 'true'];
        try {
            ConfigurationDocument::Validate($Document);
            self::fail('A string activation was accepted.');
        } catch (\InvalidArgumentException $Error) {
            self::assertSame('ender.config.module_activation_invalid', ExceptionMessages::FindAttached($Error)?->Key);
        }
    }

    public function testMissingYamlExtensionHasAnExplicitError(): void
    {
        if (extension_loaded('yaml')) { $this->markTestSkipped('Absence-only test; YAML installed.'); }
        $_SERVER['ENDER_CONFIG_BACKEND'] = 'yaml';
        mkdir($this->Root . '/settings');
        $this->expectException(\LogicException::class);
        Bootstrap::FromDirectory($this->Root)->Open();
    }

    public function testInvalidEnvironmentIsRejected(): void
    {
        $_SERVER['APP_ENV'] = '../outside';
        $this->expectException(\GalacticShrine\Ender\DotEnv\Exception\DotEnvException::class);
        Bootstrap::FromDirectory($this->Root);
    }

    public function testAssetsDoNotDeleteStoredConfiguration(): void
    {
        $this->Initialize();
        mkdir($this->Root . '/assets/CSS', 0700, true);
        file_put_contents($this->Root . '/assets/CSS/app.css', 'body{}');
        mkdir($this->Root . '/public');
        self::assertSame(0, $this->Console(['assets:install'])[0]);
        self::assertFileDoesNotExist($this->Root . '/public/CSS/app.css');
        self::assertSame(0, $this->Console(['assets:publish'])[0]);
        $Asset = $this->Root . '/public/CSS/app.' . hash('sha256', 'body{}') . '.css';
        self::assertSame('body{}', file_get_contents($Asset));
        self::assertStringContainsString('revision: 1', $this->Console(['config:status'])[1]);
    }
}
