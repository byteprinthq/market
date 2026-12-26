<?php

// The settings on the page Byteprint: ext-market::settings.<key>.label and .help.
return [
    'tab_sources' => 'Sources',
    'tab_limits' => 'Limites',
    'modrinth' => [
        'label' => 'Modrinth',
        'help' => 'Plugins, mods, modpacks, packs de données et packs de ressources. Interroge api.modrinth.com.',
    ],
    'hangar' => [
        'label' => 'Hangar',
        'help' => 'Plugins pour Paper, Velocity et Waterfall. Interroge hangar.papermc.io.',
    ],
    'spiget' => [
        'label' => 'SpigotMC',
        'help' => 'Plugins de SpigotMC, lus par api.spiget.org. Pas de sommes de contrôle ; beaucoup ne sont que des liens.',
    ],
    'umod' => [
        'label' => 'uMod',
        'help' => 'Plugins pour Rust. Interroge umod.org.',
    ],
    'thunderstore' => [
        'label' => 'Thunderstore',
        'help' => 'Mods pour Valheim. Interroge thunderstore.io. Pas de sommes de contrôle.',
    ],
    'curseforge_key' => [
        'label' => 'Clé CurseForge',
        'help' => 'CurseForge apparaît dès que vous saisissez votre propre clé de console.curseforge.com. Leurs conditions s’appliquent à vous.',
    ],
    'contact' => [
        'label' => 'Comment les sources peuvent vous joindre',
        'help' => 'Une adresse e-mail ou un site, envoyé avec chaque demande aux sources. Elles aiment en avoir un avant de bloquer quelqu’un. Vide : rien n’est envoyé.',
    ],
    'eggs' => [
        'label' => 'Eggs',
        'help' => 'Market n’apparaît que sur les serveurs avec ces eggs. Aucun choisi : sur chaque serveur pour lequel il connaît quelque chose.',
    ],
    'limit' => [
        'label' => 'Nombre maximal de fichiers par serveur',
        'help' => 'Plugins, mods et packs de données ensemble. 0 : pas de limite. Les modpacks ne comptent pas.',
    ],
    'max_mb' => [
        'label' => 'Taille maximale d’un fichier en Mo',
        'help' => 'Les fichiers plus gros ne sont ni installés ni lus pour être reconnus.',
    ],
    'keep_days' => [
        'label' => 'Jours pendant lesquels un changement peut être annulé',
        'help' => 'Les anciens fichiers attendent dans le dossier .market du serveur et comptent dans son espace disque.',
    ],
    'look' => [
        'label' => 'Chercher chaque jour des versions plus récentes',
        'help' => 'Un petit nombre dans le menu indique combien il y en a. Rien n’est jamais mis à jour tout seul.',
    ],
    'blocked' => [
        'label' => 'Projets bloqués',
        'help' => 'Un lien vers la page du projet, ou son nom dans l’adresse. Personne ne peut les trouver ni les installer.',
    ],
];
