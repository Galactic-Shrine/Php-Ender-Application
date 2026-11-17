<?php
declare(strict_types=1);
namespace GalacticShrine\Ender\Application\Tests;

use GalacticShrine\Ender\Application\ApiKernel;
use GalacticShrine\Ender\Application\Configuration;
use GalacticShrine\Ender\Application\ConfigurationLoader;
use GalacticShrine\Ender\Application\Kernel;
use GalacticShrine\Ender\Application\ModuleInterface;
use GalacticShrine\Ender\Console\Output\BufferedOutput;
use GalacticShrine\Ender\DependencyInjection\Container;
use GalacticShrine\Ender\HttpFoundation\Request;
use GalacticShrine\Ender\HttpFoundation\Response;
use GalacticShrine\Ender\Runtime\Runtime;
use PHPUnit\Framework\TestCase;

final class TestController
{
    public function __construct(private string $Greeting) {}
    public function Index(Request $Request, array $Parameters): Response { return new Response($this->Greeting . ' ' . $Parameters['name']); }
}
final class FailingModule implements ModuleInterface
{
    public static bool $Terminated = false;
    public function Register(Container $Services, Configuration $Configuration): void
    {
        $Services->Get(Runtime::class)->OnTerminate(static function (): void { self::$Terminated = true; });
        throw new \RuntimeException('private startup failure');
    }
}

final class ApplicationTest extends TestCase
{
    private string $Root;
    private mixed $OldEnv;

    protected function setUp(): void
    {
        $this->Root = sys_get_temp_dir() . '/ender-app-test-' . bin2hex(random_bytes(8));
        mkdir($this->Root, 0700);
        $this->OldEnv = [$_SERVER['APP_ENV'] ?? null, $_ENV['APP_ENV'] ?? null, getenv('APP_ENV')];
        $_SERVER['APP_ENV'] = $_ENV['APP_ENV'] = 'test';
        putenv('APP_ENV=test');
    }
    protected function tearDown(): void
    {
        foreach (['server', 'env'] as $Index => $Kind) {
            if ($Kind === 'server') {
                if ($this->OldEnv[$Index] === null) { unset($_SERVER['APP_ENV']); } else { $_SERVER['APP_ENV'] = $this->OldEnv[$Index]; }
            } else {
                if ($this->OldEnv[$Index] === null) { unset($_ENV['APP_ENV']); } else { $_ENV['APP_ENV'] = $this->OldEnv[$Index]; }
            }
        }
        putenv($this->OldEnv[2] === false ? 'APP_ENV' : 'APP_ENV=' . $this->OldEnv[2]);
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->Root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST) as $File) {
            $File->isDir() ? rmdir($File->getPathname()) : unlink($File->getPathname());
        }
        rmdir($this->Root);
    }
    private function Write(string $Relative, string $Contents): void
    {
        $Path = $this->Root . '/' . $Relative;
        if (!is_dir(dirname($Path))) { mkdir(dirname($Path), 0700, true); }
        file_put_contents($Path, $Contents);
    }
    private function Php(string $Relative, array $Contents): void { $this->Write($Relative, '<?php return ' . var_export($Contents, true) . ';'); }

    public function testPhpConfigurationEnvironmentOverrideAndListReplacement(): void
    {
        $this->Php('config/packages/framework.php', ['framework' => ['name' => 'base', 'locales' => ['fr', 'en'], 'cache' => false]]);
        $this->Php('config/packages/test/framework.php', ['framework' => ['name' => 'test', 'locales' => ['de']]]);
        $Config = (new ConfigurationLoader($this->Root, 'test'))->Packages();
        self::assertSame('test', $Config->Get('framework.name'));
        self::assertSame(['de'], $Config->Get('framework.locales'));
        self::assertFalse($Config->Get('framework.cache'));
        self::assertSame('default', $Config->Get('missing', 'default'));
    }
    public function testEnvironmentAndProjectParametersResolveOnlyOnDemand(): void
    {
        $Config = new Configuration(['file' => '%project_dir%/var/%environment%/data', 'secret' => '%env(ENDER_TEST_MISSING_ALPHA15)%'], $this->Root, 'test');
        self::assertSame($this->Root . '/var/test/data', $Config->Get('file'));
        $this->expectException(\RuntimeException::class);
        $Config->Get('secret');
    }
    public function testAmbiguousConfigurationFilesAreRejected(): void
    {
        $this->Php('config/packages/framework.php', []);
        $this->Write('config/packages/framework.yaml', "framework: {}\n");
        $this->expectException(\LogicException::class);
        (new ConfigurationLoader($this->Root, 'test'))->Packages();
    }
    public function testEnvironmentPathTraversalIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new ConfigurationLoader($this->Root, '../outside');
    }
    public function testApiLoadsControllersRoutesAndServicesFromPhp(): void
    {
        $this->Php('config/services.php', [TestController::class => ['class' => TestController::class, 'arguments' => ['Bonjour']]]);
        $this->Php('config/routes.php', ['hello' => ['path' => '/hello/{name}', 'controller' => [TestController::class, 'Index']]]);
        $Kernel = new ApiKernel($this->Root);
        self::assertSame('Bonjour Luna', $Kernel->Handle(new Request('GET', '/hello/Luna'))->Content);
        self::assertSame(404, $Kernel->Handle(new Request('GET', '/missing'))->StatusCode);
        self::assertSame(405, $Kernel->Handle(new Request('POST', '/hello/Luna'))->StatusCode);
    }
    public function testYamlLoadsPackagesRoutesAndDeclarativeServices(): void
    {
        if (!extension_loaded('yaml')) { $this->markTestSkipped('Optional ext-yaml is missing.'); }
        $this->Write('config/packages/framework.yaml', "framework:\n  name: YAML application\n");
        $this->Write('config/services.yaml', TestController::class . ":\n  class: " . TestController::class . "\n  arguments: ['Bonjour YAML']\n");
        $this->Write('config/routes.yaml', "hello:\n  path: '/hello/{name}'\n  controller: ['" . TestController::class . "', 'Index']\n");
        self::assertSame('Bonjour YAML Luna', (new ApiKernel($this->Root))->Handle(new Request('GET', '/hello/Luna'))->Content);
        self::assertSame('YAML application', (new ConfigurationLoader($this->Root, 'test'))->Packages()->Get('framework.name'));
    }
    public function testMissingYamlExtensionProducesAnExplicitError(): void
    {
        if (extension_loaded('yaml')) { $this->markTestSkipped('Absence-only test; YAML is installed.'); }
        $this->Write('config/packages/framework.yaml', "framework: {}\n");
        $this->expectExceptionMessage('optional ext-yaml');
        (new ConfigurationLoader($this->Root, 'test'))->Packages();
    }
    public function testMultipleYamlDocumentsAreRejected(): void
    {
        if (!extension_loaded('yaml')) { $this->markTestSkipped('Optional ext-yaml is missing.'); }
        $this->Write('config/packages/framework.yaml', "framework: {}\n---\nframework: {}\n");
        $this->expectException(\RuntimeException::class);
        (new ConfigurationLoader($this->Root, 'test'))->Packages();
    }
    public function testUnsafeYamlPhpDecodingIsRejectedBeforeParsing(): void
    {
        if (!extension_loaded('yaml')) { $this->markTestSkipped('Optional ext-yaml is missing.'); }
        $this->Write('config/packages/framework.yaml', "framework: {}\n");
        $Previous = ini_get('yaml.decode_php');
        ini_set('yaml.decode_php', '1');
        try {
            $this->expectExceptionMessage('Disable yaml.decode_php');
            (new ConfigurationLoader($this->Root, 'test'))->Packages();
        } finally { ini_set('yaml.decode_php', $Previous); }
    }
    public function testStartupFailureReleasesRuntimeAndDoesNotExposeDetails(): void
    {
        FailingModule::$Terminated = false;
        $this->Php('config/bundles.php', [FailingModule::class => ['all' => true]]);
        $Response = (new ApiKernel($this->Root))->Handle(new Request('GET', '/'));
        self::assertSame(500, $Response->StatusCode);
        self::assertStringNotContainsString('private startup failure', $Response->Content);
        self::assertTrue(FailingModule::$Terminated);
        self::assertStringContainsString('private startup failure', file_get_contents($this->Root . '/var/log/application.log'));
    }
    public function testDisabledModuleIsNotConstructed(): void
    {
        $this->Php('config/bundles.php', ['Missing\Module' => ['all' => true, 'test' => false]]);
        self::assertSame(0, (new Kernel($this->Root))->Console(['about'], new BufferedOutput()));
    }
    public function testAssetInstallationDoesNotDeletePersistentData(): void
    {
        $this->Write('assets/styles/app.css', 'body{color:red}');
        $this->Write('var/storage/keep.json', '{"saved":true}');
        mkdir($this->Root . '/public');
        $Output = new BufferedOutput();
        self::assertSame(0, (new Kernel($this->Root))->Console(['assets:install'], $Output));
        self::assertSame('body{color:red}', file_get_contents($this->Root . '/public/assets/styles/app.css'));
        self::assertSame('{"saved":true}', file_get_contents($this->Root . '/var/storage/keep.json'));
        self::assertStringContainsString('Assets installed: 1', $Output->GetStdout());
    }
}
