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

Le squelette hérite de `StandardWebKernel` pour découvrir les services et contrôleurs de l’espace de noms `App`. La section `modules` du stockage définit les intégrations facultatives et leurs environnements actifs. `LocaleSelectorModule` raccorde le sélecteur Web à cette déclaration. [Exemple de configuration](../Php-Ender-Documentation/APPLICATIONS.md#noyau-web-du-squelette)

WebKernel découvre les catalogues JSON, XML, XLIFF et YAML dans `Translate/` puis dans `translations/`
ou dans les répertoires déclarés par `framework.translation_directories`. Le
filtre Odyssey `trans` utilise la locale de la requête.
[Configuration des répertoires et de la langue de secours](../Php-Ender-Documentation/WEBAPP-ODYSSEY.md#catalogues-de-webkernel-et-locale-de-la-requête).

[Architecture et contrat complet](../Php-Ender-Documentation/APPLICATIONS.md). Les tests propres au projet sont intégrés à QualityAssurance.

## Configuration par tables (sources du 11 décembre 2026)

`ENDER_CONFIG_LAYOUT=tables` sélectionne le stockage typé natif MySQL/SQLite; les nouveaux projets SQL utilisent une base commune par défaut. `separate` reste disponible. Les connexions réservées sont fournies par l’environnement, après lecture du cache; les imports ne peuvent pas les remplacer. L’absence de layout conserve `ender_documents` pour les installations existantes. `config:migrate` prépare une conversion en lecture seule par défaut, avec exécution explicite dans une cible absente. [Guide complet](../Php-Ender-Documentation/CONFIGURATION-SQL.md), [tests et limites](../Php-Ender-Documentation/VALIDATION-CONFIGURATION-SQL-2026-12-11.md).


### Profils de test et documents techniques

Une connexion metier SQLite en memoire utilise `<PREFIX>_DRIVER=pdo_sqlite` et `<PREFIX>_MEMORY=1` en mode `separate`; ne pas definir `<PREFIX>_PATH` simultanement. Les coordonnees restent dans l environnement et chaque nouvelle connexion a sa propre base ephemere.

`Bootstrap::Open()` reste le stockage autoritaire de configuration. `Bootstrap::OpenDocuments()` ouvre l'adaptateur documentaire historique du même backend pour les consommateurs qui le demandent explicitement. Depuis la correction du 12 décembre 2026, DevTool n'utilise plus cette API en SQL : ses profils occupent les tables relationnelles `devtool_*`, provisionnées par `devtool:storage`, avec une révision indépendante. Les tables `package_*` restent dédiées à la configuration. [Stockage et conversion DevTool](../Php-Ender-DevTool/README.md).
