<?php

// The settings on the page Byteprint: ext-market::settings.<key>.label and .help.
return [
    'tab_sources' => 'Quellen',
    'tab_limits' => 'Grenzen',
    'modrinth' => [
        'label' => 'Modrinth',
        'help' => 'Plugins, Mods, Modpacks, Datenpakete und Ressourcenpakete. Fragt api.modrinth.com.',
    ],
    'hangar' => [
        'label' => 'Hangar',
        'help' => 'Plugins für Paper, Velocity und Waterfall. Fragt hangar.papermc.io.',
    ],
    'spiget' => [
        'label' => 'SpigotMC',
        'help' => 'Plugins von SpigotMC, gelesen über api.spiget.org. Keine Prüfsummen; viele sind nur Links.',
    ],
    'umod' => [
        'label' => 'uMod',
        'help' => 'Plugins für Rust. Fragt umod.org.',
    ],
    'thunderstore' => [
        'label' => 'Thunderstore',
        'help' => 'Mods für Valheim. Fragt thunderstore.io. Keine Prüfsummen.',
    ],
    'curseforge_key' => [
        'label' => 'CurseForge-Schlüssel',
        'help' => 'CurseForge erscheint, sobald du einen eigenen Schlüssel von console.curseforge.com einträgst. Deren Bedingungen gelten für dich.',
    ],
    'contact' => [
        'label' => 'Wie die Quellen dich erreichen',
        'help' => 'Eine E-Mail-Adresse oder Website, die bei jeder Anfrage an die Quellen mitgeht. Die haben gern eine, bevor sie jemanden sperren. Leer: Es wird nichts mitgeschickt.',
    ],
    'eggs' => [
        'label' => 'Eggs',
        'help' => 'Market erscheint nur auf Servern mit diesen Eggs. Keins gewählt: auf jedem Server, für den es etwas kennt.',
    ],
    'limit' => [
        'label' => 'Höchstzahl an Dateien je Server',
        'help' => 'Plugins, Mods und Datenpakete zusammen. 0: keine Grenze. Modpacks zählen nicht.',
    ],
    'max_mb' => [
        'label' => 'Größte Datei in MB',
        'help' => 'Größere Dateien werden weder installiert noch gelesen, um sie zu erkennen.',
    ],
    'keep_days' => [
        'label' => 'Tage, an denen sich eine Änderung zurücknehmen lässt',
        'help' => 'Die alten Dateien warten im Ordner .market des Servers und zählen zu seinem Speicherplatz.',
    ],
    'look' => [
        'label' => 'Jeden Tag nach neueren Versionen sehen',
        'help' => 'Eine kleine Zahl im Menü zeigt, wie viele es gibt. Nichts wird je von selbst aktualisiert.',
    ],
    'blocked' => [
        'label' => 'Gesperrte Projekte',
        'help' => 'Ein Link zur Projektseite oder der Name aus ihrer Adresse. Niemand kann diese finden oder installieren.',
    ],
    'tags' => [
        'label' => 'Liste der Mods, die nur Spieler brauchen',
        'help' => 'Berichtigt falsche Angaben mancher Mods, damit sie auf Servern weggelassen werden. Fragt einmal am Tag pyrohost.github.io.',
    ],
    'merge' => [
        'label' => 'Ressourcenpakete zusammenfügen',
        'help' => 'Mehrere Ressourcenpakete werden eine Datei. Die Spiele der Spieler holen sie von diesem Panel, es muss also für sie erreichbar sein.',
    ],
    'merge_mb' => [
        'label' => 'Zusammengefügte Ressourcenpakete: höchstens MB',
        'help' => 'Was alle Pakete eines Servers zusammen wiegen dürfen. Das Spiel nimmt nicht mehr als 250.',
    ],
];
