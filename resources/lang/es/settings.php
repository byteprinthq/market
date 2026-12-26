<?php

// The settings on the page Byteprint: ext-market::settings.<key>.label and .help.
return [
    'tab_sources' => 'Fuentes',
    'tab_limits' => 'Límites',
    'modrinth' => [
        'label' => 'Modrinth',
        'help' => 'Plugins, mods, modpacks, paquetes de datos y paquetes de recursos. Pregunta a api.modrinth.com.',
    ],
    'hangar' => [
        'label' => 'Hangar',
        'help' => 'Plugins para Paper, Velocity y Waterfall. Pregunta a hangar.papermc.io.',
    ],
    'spiget' => [
        'label' => 'SpigotMC',
        'help' => 'Plugins de SpigotMC, leídos a través de api.spiget.org. Sin sumas de verificación; muchos son solo enlaces.',
    ],
    'umod' => [
        'label' => 'uMod',
        'help' => 'Plugins para Rust. Pregunta a umod.org.',
    ],
    'thunderstore' => [
        'label' => 'Thunderstore',
        'help' => 'Mods para Valheim. Pregunta a thunderstore.io. Sin sumas de verificación.',
    ],
    'curseforge_key' => [
        'label' => 'Clave de CurseForge',
        'help' => 'CurseForge aparece cuando introduces una clave propia de console.curseforge.com. Se te aplican sus condiciones.',
    ],
    'contact' => [
        'label' => 'Cómo pueden contactarte las fuentes',
        'help' => 'Un correo o un sitio web que se envía con cada consulta a las fuentes. Les gusta tener uno antes de bloquear a alguien. Vacío: no se envía nada.',
    ],
    'eggs' => [
        'label' => 'Eggs',
        'help' => 'Market solo aparece en servidores con estos eggs. Ninguno elegido: en cada servidor para el que conoce algo.',
    ],
    'limit' => [
        'label' => 'Máximo de archivos por servidor',
        'help' => 'Plugins, mods y paquetes de datos juntos. 0: sin límite. Los modpacks no cuentan.',
    ],
    'max_mb' => [
        'label' => 'Archivo más grande en MB',
        'help' => 'Los archivos más grandes no se instalan ni se leen para reconocerlos.',
    ],
    'keep_days' => [
        'label' => 'Días en que se puede deshacer un cambio',
        'help' => 'Los archivos antiguos esperan en la carpeta .market del servidor y cuentan para su espacio en disco.',
    ],
    'look' => [
        'label' => 'Buscar versiones más nuevas cada día',
        'help' => 'Un pequeño número en el menú muestra cuántas hay. Nada se actualiza nunca por sí solo.',
    ],
    'blocked' => [
        'label' => 'Proyectos bloqueados',
        'help' => 'Un enlace a la página del proyecto o su nombre en la dirección. Nadie puede encontrarlos ni instalarlos.',
    ],
];
