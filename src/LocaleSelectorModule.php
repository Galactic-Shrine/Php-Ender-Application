<?php
declare(strict_types=1);
namespace GalacticShrine\Ender\Application;

use GalacticShrine\Ender\DependencyInjection\Container;
use GalacticShrine\Ender\TextManager\TextManager;
use GalacticShrine\Ender\WebAppBundle\LocaleSelector;
use GalacticShrine\Ender\WebAppBundle\WebApplication;
use GalacticShrine\Translation\Contracts\ExceptionMessages;

/** Connects the WebAppBundle selector to the stored configuration of a WebKernel. */
final class LocaleSelectorModule implements ModuleInterface
{
    /** @internal The WebKernel uses this service for the request before HTTP locale resolution. */
    public const SERVICE = 'ender.web.locale_selector';

    public function Register(Container $Services, Configuration $Configuration): void
    {
        if (!$Services->Has(WebApplication::class)) {
            throw ExceptionMessages::Attach(
                new \UnexpectedValueException('LocaleSelectorModule requires a WebKernel.'),
                'ender.config.module_incompatible',
            );
        }
        $Locales = $Configuration->Get('framework.locales', ['fr', 'en']);
        if (!is_array($Locales) || !array_is_list($Locales) || $Locales === []) {
            self::InvalidLocales();
        }
        $Choices = [];
        $Labels = ['en' => 'English', 'fr' => 'Français'];
        foreach ($Locales as $Locale) {
            $Code = is_string($Locale) ? TextManager::normalizeLanguage($Locale) : null;
            if ($Code === null || isset($Choices[$Code])) {
                self::InvalidLocales();
            }
            $Choices[$Code] = ['code' => $Code, 'label' => $Labels[$Code] ?? $Code, 'direction' => 'ltr'];
        }

        $Secure = $Configuration->Environment === 'prod';
        $Directory = $_SERVER['ENDER_LOCALE_SESSION_PATH'] ?? $_ENV['ENDER_LOCALE_SESSION_PATH']
            ?? $Configuration->ProjectDirectory . '/var/locale-sessions/' . $Configuration->Environment;
        $Services->Set(self::SERVICE, LocaleSelector::Local(array_values($Choices), $Directory,
            $Secure ? '__Host-ender_locale_session' : 'ender_locale_session_dev', $Secure));
    }

    private static function InvalidLocales(): never
    {
        throw ExceptionMessages::Attach(
            new \InvalidArgumentException('framework.locales must be a nonempty list of distinct language tags.'),
            'ender.config.module_definition_invalid',
        );
    }
}
