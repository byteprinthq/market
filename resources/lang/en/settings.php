<?php

// The settings on the page Byteprint: ext-market::settings.<key>.label and .help.
return [
    'tab_sources' => 'Sources',
    'tab_limits' => 'Limits',
    'modrinth' => [
        'label' => 'Modrinth',
        'help' => 'Plugins, mods, modpacks, data packs and resource packs. Asks api.modrinth.com.',
    ],
    'hangar' => [
        'label' => 'Hangar',
        'help' => 'Plugins for Paper, Velocity and Waterfall. Asks hangar.papermc.io.',
    ],
    'spiget' => [
        'label' => 'SpigotMC',
        'help' => 'Plugins of SpigotMC, read through api.spiget.org. No checksums; many are only links.',
    ],
    'umod' => [
        'label' => 'uMod',
        'help' => 'Plugins for Rust. Asks umod.org.',
    ],
    'thunderstore' => [
        'label' => 'Thunderstore',
        'help' => 'Mods for Valheim. Asks thunderstore.io. No checksums.',
    ],
    'curseforge_key' => [
        'label' => 'CurseForge key',
        'help' => 'CurseForge appears once you enter a key of your own from console.curseforge.com. Their terms apply to you.',
    ],
    'contact' => [
        'label' => 'How the sources can reach you',
        'help' => 'An e-mail address or a website, sent along with every question to the sources. They like to have one before they block somebody. Empty: nothing is sent.',
    ],
    'eggs' => [
        'label' => 'Eggs',
        'help' => 'Market is only shown on servers with these eggs. None chosen: on every server it knows something for.',
    ],
    'limit' => [
        'label' => 'Most files on one server',
        'help' => 'Plugins, mods and data packs together. 0: no limit. Modpacks are not counted.',
    ],
    'max_mb' => [
        'label' => 'Largest file in MB',
        'help' => 'Larger files are neither installed nor read to recognise them.',
    ],
    'keep_days' => [
        'label' => 'Days a change can be taken back',
        'help' => 'The old files wait in the folder .market of the server and count towards its disk space.',
    ],
    'look' => [
        'label' => 'Look for newer versions every day',
        'help' => 'A small number in the menu shows how many there are. Nothing is ever updated by itself.',
    ],
    'blocked' => [
        'label' => 'Blocked projects',
        'help' => 'A link to the project page, or its name in the address. Nobody can find or install these.',
    ],
    'tags' => [
        'label' => 'List of mods only players need',
        'help' => 'Corrects wrong marks of some mods, so that they are left out on servers. Asks pyrohost.github.io once a day.',
    ],
    'merge' => [
        'label' => 'Put resource packs together',
        'help' => 'Several resource packs become one file. The games of the players fetch it from this panel, so it has to be reachable for them.',
    ],
    'merge_mb' => [
        'label' => 'Resource packs put together: largest in MB',
        'help' => 'What all packs of one server may weigh together. The game takes no more than 250.',
    ],
];
