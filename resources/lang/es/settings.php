<?php

// The settings on the page Byteprint: ext-versions::settings.<key>.label and .help.
return [
    'software' => [
        'label' => 'Software',
        'help' => 'Lo que se puede elegir. Un egg puede tener su propia lista: Eggs, el egg, Versions. Quilt, NeoForge, Forge y Spigot necesitan un egg con su instalador. PowerNukkitX es un servidor para Bedrock que funciona con Java: quien tiene el Minecraft para Java no puede entrar.',
    ],
    'oldest' => [
        'label' => 'Versión más antigua de Minecraft',
        'help' => 'Por ejemplo 1.20.1. Las anteriores no se ofrecen. Vacío: todas. No vale para proxies ni Bedrock.',
    ],
    'snapshots' => [
        'label' => 'Snapshots',
        'help' => 'Las versiones sin terminar se pueden mostrar si alguien las pide. Nunca se ofrecen primero.',
    ],
    'backup' => [
        'label' => 'La copia de seguridad viene activada',
        'help' => 'Se puede desactivar para un cambio. Necesita un hueco libre entre las copias de seguridad del servidor.',
    ],
    'hours' => [
        'label' => 'Conservar las listas durante (horas)',
        'help' => 'Tiempo que se usa una lista antes de volver a preguntar a su fuente. Si una fuente no responde, se sigue usando la última lista.',
    ],
    'look' => [
        'label' => 'Buscar compilaciones más nuevas una vez al día',
        'help' => 'Pone una marca en el menú de los servidores con una compilación más antigua. No se cambia nada ni se pregunta a ningún servidor.',
    ],
];
