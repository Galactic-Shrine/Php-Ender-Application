<?php
declare(strict_types=1);
namespace GalacticShrine\Ender\Application\Tests;

use App\Controller\HomeController;
use App\Service\WelcomePage;
use App\Tests\Fixtures\Discovery\Alternative\{ExplicitController, OtherWelcome};
use App\Tests\Fixtures\Discovery\Controller\WelcomeController;
use App\Tests\Fixtures\Discovery\Service\{Greeting, Welcome};
use Closure;
use GalacticShrine\Ender\Application\{ApiKernel, Bootstrap, LocaleSelectorModule, ServiceDiscovery};
use GalacticShrine\Ender\DependencyInjection\Container;
use GalacticShrine\Ender\DependencyInjection\Exception\ContainerException;
use GalacticShrine\Ender\HttpFoundation\Request;
use GalacticShrine\Ender\Routing\Router;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ServiceDiscoveryTest extends TestCase
{
    private const PREFIX = 'App\\Tests\\Fixtures\\Discovery\\';
    private string $Skeleton;
    private string $Source;
    private string $State;
    private array $Environment;
    private Closure $Autoload;

    protected function setUp(): void
    {
        $this->Skeleton = dirname(__DIR__, 2) . '/Php-Ender-SkeletonWeb';
        $this->Source = $this->Skeleton . '/tests/Fixtures/Discovery';
        $this->State = sys_get_temp_dir() . '/ender-discovery-' . bin2hex(random_bytes(8));
        mkdir($this->State, 0700);
        $this->Environment = [$_SERVER, $_ENV];
        $this->Autoload = function (string $Class): void {
            if (str_starts_with($Class, self::PREFIX)) {
                $File = $this->Source . '/' . str_replace('\\', '/', substr($Class, strlen(self::PREFIX))) . '.php';
            } elseif (str_starts_with($Class, 'App\\')) {
                $File = $this->Skeleton . '/src/' . str_replace('\\', '/', substr($Class, 4)) . '.php';
            } else { return; }
            if (is_file($File)) { require $File; }
        };
        spl_autoload_register($this->Autoload);
        Welcome::$Constructed = WelcomeController::$Constructed = 0;
        $_SERVER['APP_ENV'] = 'test';
        $_SERVER['ENDER_CONFIG_CACHE'] = '0';
        $_SERVER['ENDER_CONFIG_KEY'] = 'discovery.' . bin2hex(random_bytes(8));
        $_SERVER['ENDER_CONFIG_SCHEMA'] = '';
    }

    protected function tearDown(): void
    {
        spl_autoload_unregister($this->Autoload);
        [$_SERVER, $_ENV] = $this->Environment;
        foreach (new \FilesystemIterator($this->State) as $File) { unlink($File->getPathname()); }
        rmdir($this->State);
    }

    public static function Backends(): array
    {
        return [['json'], ['yaml'], ['sqlite'], ['mysql']];
    }

    #[DataProvider('Backends')]
    public function testStandardWebSkeletonDiscoversItsHomeRouteInEachStore(string $Backend): void
    {
        $Bootstrap = $this->Open($Backend);
        $Document = json_decode(file_get_contents($this->Skeleton . '/resources/configuration.initial.json'), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame([], $Document['services']);
        self::assertSame([], $Document['routes']);
        self::assertArrayNotHasKey('controllers', $Document['parameters']['framework']);
        $this->Save($Bootstrap, $Document, 0);

        $Kernel = new \App\Kernel($this->Skeleton);
        try {
            $Services = $Kernel->Services();
            self::assertTrue($Services->Has(LocaleSelectorModule::SERVICE));
            self::assertSame('/', $Services->Get(Router::class)->Generate('home'));
            $Controller = $Services->Get(HomeController::class);
            self::assertSame($Services->Get(WelcomePage::class), (new \ReflectionProperty(HomeController::class, 'Page'))->getValue($Controller));
            $Response = $Kernel->Handle(new Request('GET', '/'));
            self::assertSame(200, $Response->StatusCode);
            self::assertStringContainsString('GALACTIC-SHRINE / ENDER', $Response->Content);
            self::assertStringContainsString('ender-language-dialog', $Response->Content);
        } finally { $Kernel->Terminate(); }

        $Storage = $Bootstrap->Open();
        try {
            $Snapshot = $Storage->Store->Load($Bootstrap->Key);
            self::assertSame(1, $Snapshot['revision']);
            self::assertSame([], $Snapshot['data']['services']);
            self::assertSame([], $Snapshot['data']['routes']);
        } finally { $Storage->Close(); }

        $Document['environments']['test']['modules'][LocaleSelectorModule::class] = ['all' => false];
        $this->Save($Bootstrap, $Document, 1);
        $Response = $Kernel->Handle(new Request('GET', '/'));
        self::assertSame(200, $Response->StatusCode);
        self::assertStringNotContainsString('ender-language-dialog', $Response->Content);
        self::assertSame(404, $Kernel->Handle(new Request('POST', '/_locale'))->StatusCode);
    }

    #[DataProvider('Backends')]
    public function testDiscoveryAndExplicitOverridesInTheSelectedStore(string $Backend): void
    {
        $Bootstrap = $this->Open($Backend);
        $Document = ['schema' => 1, 'parameters' => [], 'modules' => [], 'services' => [], 'commands' => [], 'routes' => []];
        $this->Save($Bootstrap, $Document, 0);
        $Kernel = $this->Kernel();
        try {
            $Kernel->Boot();
            self::assertSame(0, Welcome::$Constructed);
            self::assertSame(0, WelcomeController::$Constructed);
            self::assertSame('discovered welcome', $Kernel->Handle(new Request('GET', '/welcome'))->Content);
            self::assertSame(1, Welcome::$Constructed);
            self::assertSame(1, WelcomeController::$Constructed);
        } finally { $Kernel->Terminate(); }

        $Document['services']['named.welcome'] = ['class' => Welcome::class, 'arguments' => ['configured welcome']];
        $Document['routes']['get.override'] = ['path' => '/welcome', 'controller' => [WelcomeController::class, 'Override']];
        $this->Save($Bootstrap, $Document, 1);
        self::assertSame('explicit endpoint', $Kernel->Handle(new Request('GET', '/welcome'))->Content);
        self::assertSame('configured welcome', $Kernel->Handle(new Request('POST', '/welcome'))->Content);

        $Document['routes']['welcome'] = ['enabled' => false];
        $this->Save($Bootstrap, $Document, 2);
        self::assertSame(405, $Kernel->Handle(new Request('POST', '/welcome'))->StatusCode);
        self::assertSame('explicit endpoint', $Kernel->Handle(new Request('GET', '/welcome'))->Content);
        if ($Backend === 'sqlite') {
            $Database = new \PDO('sqlite:' . $this->State . '/configuration.sqlite');
            self::assertSame(1, (int) $Database->query('SELECT COUNT(*) FROM package_services')->fetchColumn());
            self::assertSame(0, (int) $Database->query("SELECT COUNT(*) FROM sqlite_master WHERE name = 'ender_documents'")->fetchColumn());
        }
    }

    public function testAmbiguousDependencyRequiresAnExplicitBinding(): void
    {
        $Bootstrap = $this->Open('json');
        $Document = ['schema' => 1, 'parameters' => [], 'modules' => [], 'services' => [], 'commands' => [], 'routes' => []];
        $this->Save($Bootstrap, $Document, 0);
        $Kernel = $this->Kernel(true);
        try {
            $Kernel->Boot();
            self::assertSame(0, WelcomeController::$Constructed);
            $Kernel->Services()->Get(WelcomeController::class);
            self::fail('Expected a choice of two implementations to fail.');
        } catch (ContainerException $Error) {
            self::assertSame('ender.container.autowire_ambiguous', $Error->GetTranslatableMessage()->Key);
            self::assertStringContainsString(Greeting::class, $Error->getMessage());
            self::assertSame(0, Welcome::$Constructed);
        } finally { $Kernel->Terminate(); }

        $Document['services'][Greeting::class] = ['class' => OtherWelcome::class];
        $this->Save($Bootstrap, $Document, 1);
        self::assertSame('explicit interface', $Kernel->Handle(new Request('GET', '/welcome'))->Content);
    }

    public function testExplicitControllerBindingTakesPriorityForTheDiscoveredAction(): void
    {
        $Bootstrap = $this->Open('json');
        $Document = ['schema' => 1, 'parameters' => [], 'modules' => [], 'services' => [
            WelcomeController::class => ['class' => ExplicitController::class],
        ], 'commands' => [], 'routes' => []];
        $this->Save($Bootstrap, $Document, 0);
        self::assertSame('explicit controller', $this->Kernel()->Handle(new Request('GET', '/welcome'))->Content);
        self::assertSame(0, WelcomeController::$Constructed);
    }

    public function testDiscoveryRejectsAPathOutsideTheProject(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        ServiceDiscovery::Register($this->Source, [self::PREFIX => '../Discovery'], new Container());
    }

    public function testExplicitAliasWinsAndAnUnresolvedScalarRequiresConfiguration(): void
    {
        $Services = new Container();
        $Service = new Welcome('explicit alias');
        $Services->Set('welcome.named', $Service);
        $Services->Alias(Greeting::class, 'welcome.named');
        ServiceDiscovery::Register($this->Source, [
            self::PREFIX . 'Service\\' => 'Service',
            self::PREFIX . 'Controller\\' => 'Controller',
            self::PREFIX . 'Alternative\\' => 'Alternative',
        ], $Services);
        self::assertSame('explicit alias', $Services->Get(WelcomeController::class)->Show()->Content);
        self::assertSame($Service, $Services->Get(Welcome::class));

        $Services->Autowire(new \ReflectionClass(RequiredScalar::class));
        $this->expectException(ContainerException::class);
        $this->expectExceptionMessage('Define the argument or register a service for its type.');
        $Services->Get(RequiredScalar::class);
    }

    public function testCircularConstructorDependenciesUseTheExistingCycleDetection(): void
    {
        $Services = new Container();
        $Services->Autowire(new \ReflectionClass(CircularFirst::class));
        $Services->Autowire(new \ReflectionClass(CircularSecond::class));
        try {
            $Services->Get(CircularFirst::class);
            self::fail('A constructor cycle must fail when the service is resolved.');
        } catch (ContainerException $Error) {
            self::assertSame('ender.container.circular_service', $Error->GetTranslatableMessage()->Key);
        }
    }

    public function testInferredServiceNameRemainsUnambiguousAndYieldsToALaterExplicitBinding(): void
    {
        $Services = new Container();
        $Services->Factory('welcome.initial', static fn () => new Welcome('initial'), Class: Welcome::class);
        $Services->Autowire(new \ReflectionClass(Welcome::class));
        self::assertSame(0, Welcome::$Constructed);
        self::assertSame($Services->Get('welcome.initial'), $Services->Get(Welcome::class));

        $Services->Factory('welcome.additional', static fn () => new Welcome('additional'), Class: Welcome::class);
        try {
            $Services->GetByType(Welcome::class);
            self::fail('A second named service must be considered when finding a service by type.');
        } catch (ContainerException $Error) {
            self::assertSame('ender.container.autowire_ambiguous', $Error->GetTranslatableMessage()->Key);
        }
        self::assertSame(1, Welcome::$Constructed);

        $Explicit = new Welcome('explicit');
        $Services->Set(Welcome::class, $Explicit);
        self::assertSame($Explicit, $Services->GetByType(Welcome::class));
        self::assertSame('initial', $Services->Get('welcome.initial')->Text());
    }

    public function testInstantiatingUntypedFactoryDoesNotChangeOtherConstructorCandidates(): void
    {
        $Services = new Container();
        $Services->Factory('welcome.typed', static fn () => new Welcome(), Class: Welcome::class);
        $Services->Factory('welcome.untyped', static fn () => new OtherWelcome());
        $Services->Autowire(new \ReflectionClass(WelcomeController::class));
        self::assertInstanceOf(Welcome::class, $Services->GetByType(Greeting::class));
        self::assertInstanceOf(OtherWelcome::class, $Services->Get('welcome.untyped'));
        self::assertSame('discovered welcome', $Services->Get(WelcomeController::class)->Show()->Content);
    }

    private function Kernel(bool $Alternative = false): ApiKernel
    {
        $Paths = [self::PREFIX . 'Service\\' => 'Service', self::PREFIX . 'Controller\\' => 'Controller'];
        if ($Alternative) { $Paths[self::PREFIX . 'Alternative\\'] = 'Alternative'; }
        return new class($this->Source, $Paths) extends ApiKernel {
            public function __construct(string $Source, private readonly array $Paths) { parent::__construct($Source); }
            protected function DiscoveryPaths(): array { return $this->Paths; }
        };
    }

    private function Open(string $Backend): Bootstrap
    {
        if ($Backend === 'yaml' && !extension_loaded('yaml')) { self::markTestSkipped('Optional YAML extension missing.'); }
        $Sql = in_array($Backend, ['mysql', 'sqlite'], true);
        $_SERVER['ENDER_CONFIG_BACKEND'] = $Backend;
        $_SERVER['ENDER_CONFIG_LAYOUT'] = $Sql ? 'tables' : 'documents';
        $_SERVER['ENDER_CONFIG_DATABASE_MODE'] = $Sql ? 'shared' : '';
        $_SERVER['ENDER_CONFIG_PATH'] = $Backend === 'sqlite' ? $this->State . '/configuration.sqlite' : $this->State;
        if ($Backend === 'mysql') {
            $Database = getenv('ENDER_TEST_CONFIG_MYSQL_DATABASE');
            if ($Database === false || $Database === '') { self::markTestSkipped('Isolated MySQL configuration database not configured.'); }
            self::assertStringStartsWith('ender_test_', $Database);
            $_SERVER['DB_NAME'] = $Database;
            foreach (['HOST', 'PORT', 'USER', 'PASSWORD'] as $Setting) {
                $_SERVER['DB_' . $Setting] = getenv('ENDER_TEST_CONFIG_MYSQL_' . $Setting);
            }
        }
        $Bootstrap = Bootstrap::FromDirectory($this->Source);
        $Storage = $Bootstrap->Open(true);
        try { $Storage->Initialize(); }
        finally { $Storage->Close(); }
        return $Bootstrap;
    }

    private function Save(Bootstrap $Bootstrap, array $Document, int $Revision): void
    {
        $Storage = $Bootstrap->Open();
        try { $Storage->Store->Save($Bootstrap->Key, $Revision, $Document); }
        finally { $Storage->Close(); }
    }
}

final class RequiredScalar
{
    public function __construct(public readonly string $Value) {}
}

final class CircularFirst
{
    public function __construct(public readonly CircularSecond $Other) {}
}

final class CircularSecond
{
    public function __construct(public readonly CircularFirst $Other) {}
}
