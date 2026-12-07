# ender/application — alpha.18

Noyau CLI/API/web dont la configuration provient exclusivement d'un document versionné dans le stockage choisi : MySQL, SQLite, JSON ou YAML.

Les paramètres, modules, services, commandes, routes et surcharges d'environnement sont stockés ensemble. Bootstrap lit uniquement l'environnement et les coordonnées nécessaires pour accéder à ce document. ConfigurationLoader utilise ender/storage-config ; les variantes SQL utilisent le projet optionnel ender/doctrine-dbal.

Le noyau ne charge plus les fichiers PHP du dossier config et ne relit jamais un modèle d'installation comme solution de secours. Un stockage manquant ou indisponible provoque une erreur explicite, journalisée pour HTTP.

    php bin/console config:init --file=resources/configuration.initial.json --execute
    php bin/console config:status
    php bin/console config:export --file=var/configuration-edit.json
    php bin/console config:import --file=var/configuration-edit.json --expected-revision=1 --execute

L'initialisation refuse l'écrasement ; l'import vérifie la révision attendue. L'export peut contenir les paramètres privés de l'application et refuse une destination existante.

Les classes Kernel, ApiKernel et WebKernel conservent leur rôle. API/CLI ne nécessitent pas Odyssey ; WebKernel requiert ender/webapp. Les services déclaratifs acceptent une classe ou une fabrique, des références à des services/paramètres et des fournisseurs paresseux.

WebKernel découvre les catalogues JSON, XML, XLIFF et YAML dans `translations/`
ou dans les répertoires déclarés par `framework.translation_directories`. Le
filtre Odyssey `trans` utilise la locale de la requête.
[Configuration des répertoires et de la langue de secours](../Php-Ender-Documentation/WEBAPP-ODYSSEY.md#catalogues-de-webkernel-et-locale-de-la-requête).

[Architecture et contrat complet](../Php-Ender-Documentation/APPLICATIONS.md). Les tests propres au projet sont intégrés à QualityAssurance.
