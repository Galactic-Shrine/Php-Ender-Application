# Ender Application

Composant optionnel **ender/application**. Il organise les applications autour de App\\Kernel, config/, bin/console et des dépendances Composer propres à chaque projet.

Kernel fournit le cycle CLI ; ApiKernel ajoute routes et contrôleurs avec ender/http-kernel ; WebKernel utilise ender/webapp et Odyssey. Les dépendances HTTP et templates restent à sélectionner explicitement par l'application.

Configuration PHP par défaut ; YAML facultatif via ext-yaml. Chargement déterministe des packages, surcharges par environnement, services explicites et routes nommées. Les fichiers de même nom dans plusieurs formats sont refusés. Les modules de config/bundles.php implémentent ModuleInterface et sont activés par environnement.

Commandes intégrées : about et assets:install. Cette dernière copie les sources assets/ vers public/assets/ sans supprimer les données var/storage/.

[Configuration détaillée](../Php-Ender-Documentation/APPLICATIONS.md). Tests propres dans tests/, inclus dans l'assurance qualité. Aucun générateur de projet n'est implémenté ici : le futur générateur interactif sera en C#.
