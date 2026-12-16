<?php

declare(strict_types=1);

namespace GalacticShrine\Ender\Application;

use GalacticShrine\Ender\HttpFoundation\Request;
use GalacticShrine\Translation\Contracts\ExceptionMessages;

/**
 * [EN] Immutable selection from the application's named route collections.
 * [FR] Sélection immuable parmi les collections de routes nommées de l'application.
 */
final readonly class SiteRouting implements ConfigurationSchemaProvider {

    public const ATTRIBUTE = 'ender.site';

    /** @param array<string, list<string>> $Collections */
    private function __construct(public ?string $Site, private array $Collections) {}

    /** Optional SQL schema. Existing single-site stores need no new table. */
    public static function Packages(): array {
        return ['multisite' => ['sites' => 'json']];
    }

    /**
     * [EN] Only an absent configuration enables unrestricted single-site routing.
     * [FR] Seule l'absence de configuration conserve le routage monosite sans restriction.
     */
    public static function Select(Configuration $Configuration, ?Request $Request): ?self {
        $Absent = new \stdClass();
        $Settings = $Configuration->Get('multisite', $Absent);
        if ($Settings === $Absent) {
            return null;
        }
        if (!is_array($Settings) || array_keys($Settings) !== ['sites']
            || !is_array($Settings['sites']) || $Settings['sites'] === []) {
            self::Invalid('Expected a non-empty multisite.sites map.');
        }

        $Hosts = $Collections = $Names = [];
        foreach ($Settings['sites'] as $Name => $Definition) {
            if (!is_string($Name) || !preg_match('/\A[A-Z][A-Za-z0-9]{0,63}\z/', $Name)
                || isset($Names[strtolower($Name)]) || !is_array($Definition)
                || array_diff(array_keys($Definition), ['host', 'aliases', 'routes'])) {
                self::Invalid('Invalid or ambiguous site name or definition.');
            }
            $Names[strtolower($Name)] = true;
            $Aliases = array_key_exists('aliases', $Definition) ? $Definition['aliases'] : [];
            $Routes = $Definition['routes'] ?? null;
            if (!is_array($Aliases) || !array_is_list($Aliases) || !is_array($Routes) || !array_is_list($Routes)) {
                self::Invalid("Expected lists of aliases and route names for site $Name.");
            }
            foreach ([$Definition['host'] ?? null, ...$Aliases] as $Domain) {
                if (!is_string($Domain) || !self::ValidDomain($Domain) || isset($Hosts[strtolower($Domain)])) {
                    self::Invalid("Invalid or duplicate domain for site $Name.");
                }
                $Hosts[strtolower($Domain)] = $Name;
            }
            foreach ($Routes as $Route) {
                if (!is_string($Route) || trim($Route) === '') {
                    self::Invalid("Invalid route name for site $Name.");
                }
            }
            $Collections[$Name] = $Routes;
        }

        $Host = $Request === null ? null : self::RequestHost($Request);
        return new self($Host === null ? null : ($Hosts[$Host] ?? null), $Collections);
    }

    private static function ValidDomain(string $Domain): bool {
        return strlen($Domain) <= 253 && !str_ends_with($Domain, '.')
            && filter_var($Domain, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false;
    }

    private static function RequestHost(Request $Request): ?string {
        $Authority = null;
        foreach ($Request->Headers as $Header => $Value) {
            if (is_string($Header) && strcasecmp($Header, 'host') === 0) {
                if ($Authority !== null || !is_string($Value)) {
                    return null;
                }
                $Authority = $Value;
            }
        }
        if ($Authority === null || strlen($Authority) > 259) {
            return null;
        }
        [$Host, $Port] = array_pad(explode(':', $Authority, 2), 2, null);
        if ($Port !== null && (!preg_match('/\A[0-9]{1,5}\z/', $Port) || (int) $Port < 1 || (int) $Port > 65535)) {
            return null;
        }
        return self::ValidDomain($Host) ? strtolower($Host) : null;
    }

    /**
     * [EN] Filter before endpoint arbitration. An unbound boot exposes no site routes.
     * [FR] Filtre avant le contrôle des conflits. Sans hôte, aucune route de site n'est exposée.
     */
    public function Filter(array $Routes): array {
        foreach ($this->Collections as $Name => $Names) {
            foreach ($Names as $Route) {
                if (!isset($Routes[$Route])) {
                    self::Invalid("Unknown route '$Route' configured for site $Name.");
                }
            }
        }
        return $this->Site === null ? [] : array_intersect_key($Routes, array_flip($this->Collections[$this->Site]));
    }

    private static function Invalid(string $Diagnostic): never {
        throw ExceptionMessages::Attach(
            new \InvalidArgumentException($Diagnostic),
            'ender.config.route_definition_invalid',
        );
    }
}
