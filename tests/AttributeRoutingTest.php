<?php
declare(strict_types=1);
namespace GalacticShrine\Ender\Application\Tests;

use GalacticShrine\Ender\Application\{ApiKernel, Bootstrap, ConfigurationDocument};
use GalacticShrine\Ender\DoctrineDbal\ConnectionFactory;
use GalacticShrine\Ender\FrameworkBundle\Controller\AbstractController;
use GalacticShrine\Ender\HttpFoundation\{Request, Response};
use GalacticShrine\Ender\Routing\Attribute\Route;
use GalacticShrine\Ender\Routing\Router;
use GalacticShrine\Ender\Routing\Exception\RouteNotFoundException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AttributedController extends AbstractController
{
    public static int $Constructed = 0;
    public function __construct() { self::$Constructed++; }
    #[Route('/attribute/{name}', name: 'attribute_show')]
    #[Route('/alias/{name}', name: 'attribute_alias')]
    public function Show(Request $Request, array $Parameters): Response
    {
        return $this->Json(['name' => $Parameters['name'], 'path' => $this->GetRequest()->Path]);
    }
    #[Route('/attribute/{name}', name: 'attribute_save', methods: ['POST'])]
    public function Save(Request $Request, array $Parameters): Response
    {
        return $this->RedirectToRoute('attribute_show', ['name' => $Parameters['name']]);
    }
}
final class InvalidAttributedController
{
    #[Route('/private', name: 'private')]
    private function Hidden(): Response { return new Response(); }
}
final class DuplicateAttributedController
{
    #[Route('/duplicate', name: 'attribute_show')]
    public function Action(): Response { return new Response(); }
}

final class AttributeRoutingTest extends TestCase
{
    private string $Root;
    private array $Environment;
    private ?Bootstrap $Mysql = null;
    protected function setUp(): void
    {
        $this->Root = sys_get_temp_dir() . '/ender-attribute-routes-' . bin2hex(random_bytes(8));
        mkdir($this->Root, 0700);
        $this->Environment = [$_SERVER, $_ENV];
        $_SERVER['APP_ENV'] = 'test';
        $_SERVER['ENDER_CONFIG_CACHE'] = '1';
        $_SERVER['ENDER_CONFIG_KEY'] = 'application';
        AttributedController::$Constructed = 0;
    }
    protected function tearDown(): void
    {
        if ($this->Mysql !== null) {
            $Database = ConnectionFactory::Create($this->Mysql->ConnectionParameters());
            try { $Database->executeStatement('DELETE FROM ender_documents WHERE document_key = ?', ['application']); }
            finally { $Database->close(); }
        }
        [$_SERVER, $_ENV] = $this->Environment;
        gc_collect_cycles();
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->Root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $File) {
            $File->isDir() ? rmdir($File->getPathname()) : unlink($File->getPathname());
        }
        rmdir($this->Root);
    }
    private function Document(): array
    {
        return ['schema' => 1, 'parameters' => ['framework' => ['controllers' => [AttributedController::class]]],
            'modules' => [], 'services' => [AttributedController::class => ['class' => AttributedController::class]],
            'commands' => [], 'routes' => ['attribute_show' => ['enabled' => false]],
            'environments' => ['test' => ['routes' => ['attribute_show' => ['enabled' => true]]]]];
    }
    private function Seed(array $Document, string $Backend = 'sqlite'): Bootstrap
    {
        if ($Backend === 'mysql') {
            $Name = getenv('ENDER_TEST_CONFIG_MYSQL_DATABASE');
            if ($Name === false || $Name === '') { self::markTestSkipped('Isolated MySQL configuration database not configured.'); }
            if (!str_starts_with($Name, 'ender_test_')) { throw new \RuntimeException('MySQL tests require an ender_test_ database.'); }
            foreach (['HOST' => '127.0.0.1', 'PORT' => '3306', 'USER' => '', 'PASSWORD' => '', 'DATABASE' => $Name] as $Suffix => $Default) {
                $_SERVER[$Suffix === 'DATABASE' ? 'DB_NAME' : 'DB_' . $Suffix] = getenv('ENDER_TEST_CONFIG_MYSQL_' . $Suffix) ?: $Default;
            }
        }
        $_SERVER['ENDER_CONFIG_BACKEND'] = $Backend;
        $_SERVER['ENDER_CONFIG_PATH'] = $this->Root . ($Backend === 'sqlite' ? '/settings.sqlite' : '/settings');
        $Bootstrap = Bootstrap::FromDirectory($this->Root);
        if ($Backend === 'mysql') { $this->Mysql = $Bootstrap; }
        $Storage = $Bootstrap->Open(true);
        try { $Storage->Initialize(); $Storage->Store->Save('application', 0, $Document); }
        finally { $Storage->Close(); }
        return $Bootstrap;
    }
    public static function Backends(): array { return [['sqlite'], ['json'], ['yaml'], ['mysql']]; }
    #[DataProvider('Backends')]
    public function testActivationChangesAcrossRequestsAndPreservesControllerHelpers(string $Backend): void
    {
        if ($Backend === 'yaml' && !extension_loaded('yaml')) { self::markTestSkipped('Optional YAML extension missing.'); }
        $Bootstrap = $this->Seed($this->Document(), $Backend);
        $Kernel = new ApiKernel($this->Root);
        self::assertSame(404, $Kernel->Handle(new Request('GET', '/missing'))->StatusCode);
        self::assertSame(0, AttributedController::$Constructed, 'Discovery must not instantiate controllers.');
        $Response = $Kernel->Handle(new Request('GET', '/attribute/Luna'));
        self::assertSame(200, $Response->StatusCode);
        self::assertSame(['name' => 'Luna', 'path' => '/attribute/Luna'], json_decode($Response->Content, true));
        self::assertSame(200, $Kernel->Handle(new Request('GET', '/alias/Luna'))->StatusCode);
        self::assertSame(405, $Kernel->Handle(new Request('DELETE', '/attribute/Luna'))->StatusCode);
        self::assertSame(302, $Kernel->Handle(new Request('POST', '/attribute/Luna'))->StatusCode);
        $Storage = $Bootstrap->Open();
        try {
            $Snapshot = $Storage->Store->Load('application');
            $Snapshot['data']['environments']['test']['routes']['attribute_show']['enabled'] = false;
            $Storage->Store->Save('application', $Snapshot['revision'], $Snapshot['data']);
        } finally { $Storage->Close(); }
        // POST still owns this path; the disabled GET disappears from matching and generated URLs.
        self::assertSame(405, $Kernel->Handle(new Request('GET', '/attribute/Luna'))->StatusCode);
        self::assertSame(405, $Kernel->Handle(new Request('HEAD', '/attribute/Luna'))->StatusCode);
        self::assertSame(200, $Kernel->Handle(new Request('GET', '/alias/Luna'))->StatusCode);
        try {
            $Kernel->Services()->Get(Router::class)->Generate('attribute_show', ['name' => 'Luna']);
            self::fail('Disabled route must not be available for URL generation.');
        } catch (RouteNotFoundException) { self::assertTrue(true); }
        finally { $Kernel->Terminate(); }
    }
    public function testDisabledRouteHasNoMatchingOrOptionsEndpoint(): void
    {
        $Document = $this->Document();
        $Document['routes']['attribute_alias'] = ['enabled' => false];
        $this->Seed($Document);
        foreach (['GET', 'HEAD', 'OPTIONS', 'POST'] as $Method) {
            self::assertSame(404, (new ApiKernel($this->Root))->Handle(new Request($Method, '/alias/Luna'))->StatusCode);
        }
    }
    public static function InvalidConfigurations(): array
    {
        return [['unknown'], ['duplicate-name'], ['duplicate-attribute'], ['duplicate-endpoint'], ['private'], ['string-flag']];
    }
    #[DataProvider('InvalidConfigurations')]
    public function testAmbiguousOrInvalidRoutesFailExplicitly(string $Case): void
    {
        $Document = $this->Document();
        if ($Case === 'unknown') { $Document['routes']['typo'] = ['enabled' => false]; }
        if ($Case === 'duplicate-name' || $Case === 'duplicate-endpoint') {
            $Document['routes'][$Case === 'duplicate-name' ? 'attribute_show' : 'conflict'] = [
                'path' => '/attribute/{other}', 'controller' => [AttributedController::class, 'Show']];
            unset($Document['environments']);
            if ($Case === 'duplicate-endpoint') { $Document['routes']['attribute_show']['enabled'] = true; }
        }
        if ($Case === 'private' || $Case === 'duplicate-attribute') {
            $Class = $Case === 'private' ? InvalidAttributedController::class : DuplicateAttributedController::class;
            $Document['parameters']['framework']['controllers'][] = $Class;
            $Document['services'][$Class] = ['class' => $Class];
        }
        if ($Case === 'string-flag') { $Document['routes']['attribute_show']['enabled'] = 'false'; }
        $this->Seed($Document);
        $Kernel = new ApiKernel($this->Root);
        try { $Kernel->Boot(); self::fail('Invalid route declaration was accepted.'); }
        catch (\InvalidArgumentException $Error) { self::assertNotSame('', $Error->getMessage()); }
        finally { $Kernel->Terminate(); }
    }
    public function testActivationOverrideKeepsConfiguredRouteDefinition(): void
    {
        $Document = $this->Document();
        $Document['routes']['stored'] = ['path' => '/stored', 'controller' => [AttributedController::class, 'Show']];
        $Document['environments']['test']['routes']['stored'] = ['enabled' => false];
        $Resolved = ConfigurationDocument::Resolve($Document, 'test');
        self::assertSame('/stored', $Resolved['routes']['stored']['path']);
        self::assertFalse($Resolved['routes']['stored']['enabled']);
        $this->Seed($Document);
        self::assertSame(404, (new ApiKernel($this->Root))->Handle(new Request('GET', '/stored'))->StatusCode);
    }
}
