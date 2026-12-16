<?php

declare(strict_types=1);

namespace GalacticShrine\Ender\Application\Tests;

use GalacticShrine\Ender\Application\{ApiKernel, Bootstrap, Configuration, LocaleSelectorModule, SiteRouting, StandardWebKernel};
use GalacticShrine\Ender\FrameworkBundle\Controller\AbstractController;
use GalacticShrine\Ender\HttpFoundation\{Request, Response};
use GalacticShrine\Ender\OdysseyBridge\ThemeContext;
use GalacticShrine\Ender\Routing\Attribute\Route;
use GalacticShrine\Ender\Routing\Exception\RouteNotFoundException;
use GalacticShrine\Ender\Routing\Router;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MainSiteController extends AbstractController {

    #[Route('/', name: 'main.home')]
    public function Home(Request $Request): Response {
        return $this->Render('Home', ['site' => $Request->Attribute(SiteRouting::ATTRIBUTE)]);
    }

    #[Route('/main', name: 'main.only')]
    public function Only(): Response {
        return new Response('Main only');
    }
}

final class PortalController extends AbstractController {

    #[Route('/', name: 'portal.home')]
    public function Home(Request $Request): Response {
        return $this->Render('Home', ['site' => $Request->Attribute(SiteRouting::ATTRIBUTE)]);
    }

    #[Route('/main', name: 'portal.post', methods: ['POST'])]
    public function Post(): Response {
        return new Response('Portal only');
    }

    public function Shared(Request $Request): Response {
        return new Response($Request->Attribute(SiteRouting::ATTRIBUTE));
    }
}

final class MultisiteRoutingTest extends TestCase {

    private string $Root;
    private array $Environment;

    protected function setUp(): void {
        $this->Environment = [$_SERVER, $_ENV];
        $this->Root = sys_get_temp_dir() . '/ender-sites-' . bin2hex(random_bytes(10));
        foreach (['Main', 'Portal'] as $Name) {
            $Directory = $this->Root . '/Templates/Views/' . $Name;
            mkdir($Directory, 0700, true);
            file_put_contents($Directory . '/Home.odyssey', $Name . ' view / {{ site }}');
        }
        $_SERVER['APP_ENV'] = 'test';
        $_SERVER['ENDER_CONFIG_CACHE'] = '1';
        $_SERVER['ENDER_CONFIG_KEY'] = 'sites';
        $_SERVER['ENDER_LOCALE_SESSION_PATH'] = $this->Root . '/sessions';
        $_SERVER['TEST_ENDER_MAIN'] = 'www.example.test';
    }

    protected function tearDown(): void {
        [$_SERVER, $_ENV] = $this->Environment;
        gc_collect_cycles();
        $Files = new \RecursiveDirectoryIterator($this->Root, \FilesystemIterator::SKIP_DOTS);
        foreach (new \RecursiveIteratorIterator($Files, \RecursiveIteratorIterator::CHILD_FIRST) as $File) {
            $File->isDir() ? rmdir($File->getPathname()) : unlink($File->getPathname());
        }
        rmdir($this->Root);
    }

    private function Document(): array {
        return [
            'schema' => 1,
            'parameters' => [
                'framework' => ['controllers' => [MainSiteController::class, PortalController::class]],
                'odyssey' => ['cache' => true],
                'multisite' => ['sites' => [
                    'Main' => ['host' => '%env(TEST_ENDER_MAIN)%', 'aliases' => ['example.test'],
                        'routes' => ['main.home', 'main.only', 'shared']],
                    'Portal' => ['host' => 'portal.example.test', 'routes' => ['portal.home', 'portal.post', 'shared']],
                ]],
            ],
            'services' => [
                MainSiteController::class => ['class' => MainSiteController::class],
                PortalController::class => ['class' => PortalController::class],
            ],
            'routes' => [
                'shared' => ['path' => '/shared', 'controller' => [PortalController::class, 'Shared']],
                'unlisted' => ['path' => '/unlisted', 'controller' => [MainSiteController::class, 'Only']],
            ],
            'modules' => [LocaleSelectorModule::class => ['test' => true]],
            'commands' => [],
        ];
    }

    private function Seed(array $Document, string $Backend = 'json'): void {
        $_SERVER['ENDER_CONFIG_BACKEND'] = $Backend;
        $_SERVER['ENDER_CONFIG_SCHEMA'] = $Backend === 'sqlite' ? SiteRouting::class : '';
        $_SERVER['ENDER_CONFIG_LAYOUT'] = $Backend === 'sqlite' ? 'tables' : 'documents';
        $_SERVER['ENDER_CONFIG_DATABASE_MODE'] = $Backend === 'sqlite' ? 'shared' : '';
        $_SERVER['ENDER_CONFIG_PATH'] = $this->Root . ($Backend === 'sqlite' ? '/settings.sqlite' : '/settings');
        $Bootstrap = Bootstrap::FromDirectory($this->Root);
        $Storage = $Bootstrap->Open(true);
        try {
            $Storage->Initialize();
            $Storage->Store->Save($Bootstrap->Key, 0, $Document);
        } finally {
            $Storage->Close();
        }
    }

    public static function Stores(): array {
        return [['json'], ['sqlite']];
    }

    #[DataProvider('Stores')]
    public function testOneKernelChoosesTheControllerAndOdysseyViewBeforeRouting(string $Backend): void {
        $this->Seed($this->Document(), $Backend);
        $Kernel = new StandardWebKernel($this->Root);
        $Kernel->Boot(); // A console-style boot must never bind the next request to a default site.
        foreach ([
            'WWW.Example.Test:8443' => 'Main',
            'portal.example.test' => 'Portal',
            'example.test' => 'Main',
        ] as $Host => $Site) {
            $Request = Request::FromGlobals(['HTTP_HOST' => $Host, 'REQUEST_URI' => '/']);
            $Response = $Kernel->Handle($Request);
            self::assertSame(200, $Response->StatusCode);
            self::assertSame($Site . ' view / ' . $Site, $Response->Content);
            self::assertNull($Request->Attribute(SiteRouting::ATTRIBUTE));
            self::assertSame($Site, $Kernel->Handle(new Request('GET', '/shared', ['host' => $Host]))->Content);
            self::assertSame(404, $Kernel->Handle(new Request('GET', '/unlisted', ['host' => $Host]))->StatusCode);
        }

        $Portal = ['host' => 'portal.example.test'];
        $Denied = $Kernel->Handle(new Request('GET', '/main', $Portal));
        self::assertSame(405, $Denied->StatusCode);
        self::assertSame('POST, OPTIONS', $Denied->Header('allow'));
        self::assertSame('Portal only', $Kernel->Handle(new Request('POST', '/main', $Portal))->Content);
        self::assertSame(405, $Kernel->Handle(new Request('POST', '/main', ['host' => 'example.test']))->StatusCode);
        $Options = $Kernel->Handle(new Request('OPTIONS', '/main', ['host' => 'example.test']));
        self::assertSame(204, $Options->StatusCode);
        self::assertSame('GET, HEAD, OPTIONS', $Options->Header('allow'));
        $Head = $Kernel->Handle(new Request('HEAD', '/', $Portal));
        self::assertSame(200, $Head->StatusCode);
        self::assertSame('', $Head->Content);
        if ($Backend === 'sqlite') {
            $Database = new \PDO('sqlite:' . $this->Root . '/settings.sqlite');
            self::assertSame(1, (int) $Database->query('SELECT COUNT(*) FROM package_multisite')->fetchColumn());
            self::assertSame(0, (int) $Database->query("SELECT COUNT(*) FROM sqlite_master WHERE name='ender_documents'")->fetchColumn());
        }
    }

    public function testStandardDiscoveryScopesBothMatchingAndUrlGeneration(): void {
        $Document = $this->Document();
        unset($Document['parameters']['framework']['controllers']);
        $Document['services'] = $Document['routes'] = [];
        $Directory = $this->Root . '/src/Controller';
        mkdir($Directory, 0700, true);
        foreach (['Main', 'Portal'] as $Name) {
            $Route = strtolower($Name) . '.home';
            $Document['parameters']['multisite']['sites'][$Name]['routes'] = [$Route];
            $File = $Directory . '/' . $Name . 'MultisiteController.php';
            file_put_contents($File, strtr(<<<'PHP'
                <?php
                namespace App\Controller;
                use GalacticShrine\Ender\HttpFoundation\Response;
                use GalacticShrine\Ender\Routing\Attribute\Route;
                use GalacticShrine\Ender\Routing\Router;

                final class __SITE__MultisiteController {
                    public function __construct(private Router $Router) {}

                    #[Route('/', name: '__ROUTE__')]
                    public function Index(): Response {
                        return new Response(self::class . ' ' . $this->Router->Generate('__ROUTE__'));
                    }
                }
                PHP, ['__SITE__' => $Name, '__ROUTE__' => $Route]));
            require $File;
        }
        $this->Seed($Document);
        $Kernel = new class($this->Root) extends StandardWebKernel {
            public Router $Selected;
            protected function AfterBoot(): void {
                parent::AfterBoot();
                $this->Selected = $this->Services()->Get(Router::class);
            }
        };
        foreach (['example.test' => 'Main', 'portal.example.test' => 'Portal'] as $Host => $Name) {
            $Response = $Kernel->Handle(new Request('GET', '/', ['Host' => $Host]));
            self::assertSame(200, $Response->StatusCode);
            self::assertSame('App\\Controller\\' . $Name . 'MultisiteController /', $Response->Content);
            $Other = $Name === 'Main' ? 'portal.home' : 'main.home';
            try {
                $Kernel->Selected->Generate($Other);
                self::fail('A route from the other site was registered.');
            } catch (RouteNotFoundException $Error) {
                self::assertSame('ender.routing.name_unknown', $Error->GetTranslatableMessage()->Key);
            }
        }
    }

    public function testInvalidOrUnknownHostsNeverReachRuntimeOrLocaleSelection(): void {
        $this->Seed($this->Document());
        $Kernel = new class($this->Root) extends StandardWebKernel {
            public int $Boots = 0;
            protected function AfterBoot(): void {
                ++$this->Boots;
                parent::AfterBoot();
            }
        };
        foreach ([
            [], ['host' => 'unknown.test', 'x-forwarded-host' => 'example.test'],
            ['host' => 'example.test.other'], ['host' => 'example.test,portal.example.test'],
            ['host' => 'example.test:0'], ['host' => 'example.test:65536'], ['host' => 'example.test:xyz'],
            ['host' => 'example.test/path'], ['host' => 'user@example.test'], ['host' => "example.test\r\n"],
            ['host' => 'example.test', 'Host' => 'portal.example.test'],
        ] as $Headers) {
            $Response = $Kernel->Handle(new Request('POST', '/_locale', $Headers));
            self::assertSame(400, $Response->StatusCode);
            self::assertSame('', $Response->Content);
            self::assertSame([], $Response->Cookies);
        }
        self::assertSame(0, $Kernel->Boots);
        self::assertSame(400, $Kernel->Handle(new Request('GET', '/', ['Host' => 'unknown.test']))->StatusCode);
        self::assertSame(200, $Kernel->Handle(new Request('GET', '/', ['Host' => 'example.test']))->StatusCode);
        self::assertSame(1, $Kernel->Boots);
    }

    public function testApiUsesTheSameSelectionWithoutWebServices(): void {
        $Document = $this->Document();
        $Document['modules'] = [];
        $this->Seed($Document);
        $Kernel = new ApiKernel($this->Root);
        self::assertSame('Portal', $Kernel->Handle(new Request('GET', '/shared', ['host' => 'portal.example.test']))->Content);
        self::assertSame('Main', $Kernel->Handle(new Request('GET', '/shared', ['host' => 'example.test']))->Content);
        self::assertSame(400, $Kernel->Handle(new Request('GET', '/shared'))->StatusCode);
    }

    public function testAnExplicitThemeMustBelongToTheSelectedSite(): void {
        $this->Seed($this->Document());
        $Directory = $this->Root . '/Templates/Themes/Aurora/Views/Main';
        mkdir($Directory, 0700, true);
        file_put_contents($Directory . '/Home.odyssey', 'Aurora / {{ site }}');
        $Kernel = new class($this->Root) extends StandardWebKernel {
            protected function ResolveThemeContext(Configuration $Configuration): ?ThemeContext {
                return new ThemeContext('Main', ['Aurora'], 'Aurora');
            }
        };
        self::assertSame('Aurora / Main', $Kernel->Handle(new Request('GET', '/', ['Host' => 'example.test']))->Content);
        $Other = $Kernel->Handle(new Request('GET', '/', ['Host' => 'portal.example.test']));
        self::assertSame(500, $Other->StatusCode);
        self::assertStringNotContainsString('Aurora', $Other->Content);
    }

    public function testSingleSiteStillAcceptsRequestsWithoutAHostAndAllDeclaredRoutes(): void {
        $Document = $this->Document();
        unset($Document['parameters']['multisite']);
        $Document['parameters']['framework']['controllers'] = [MainSiteController::class];
        $this->Seed($Document);
        $Kernel = new StandardWebKernel($this->Root);
        self::assertSame('/main', $Kernel->Services()->Get(Router::class)->Generate('main.only'));
        self::assertSame('Main only', $Kernel->Handle(new Request('GET', '/main'))->Content);
        self::assertSame('Main only', $Kernel->Handle(new Request('GET', '/unlisted', ['host' => 'any.test']))->Content);
    }

    public static function InvalidPolicies(): array {
        return [
            'empty' => [[]],
            'alias collision' => [['host' => 'EXAMPLE.TEST', 'routes' => ['portal.home']]],
            'wildcard' => [['host' => '*.example.test', 'routes' => ['portal.home']]],
            'authority' => [['host' => 'portal.example.test:80', 'routes' => ['portal.home']]],
            'unknown route' => [['host' => 'portal.example.test', 'routes' => ['missing']]],
            'same site conflict' => [['host' => 'portal.example.test', 'routes' => ['main.home', 'portal.home']]],
        ];
    }

    #[DataProvider('InvalidPolicies')]
    public function testMalformedPoliciesAndSameSiteConflictsFailClosed(array $Portal): void {
        $Document = $this->Document();
        $Document['parameters']['multisite']['sites']['Portal'] = $Portal;
        $this->Seed($Document);
        $Response = (new StandardWebKernel($this->Root))->Handle(new Request('GET', '/', ['host' => 'portal.example.test']));
        self::assertSame(500, $Response->StatusCode);
        self::assertStringNotContainsString('example.test', $Response->Content);
    }
}
