<?php

// The settings on the page Byteprint: ext-versions::settings.<key>.label and .help.
return [
    'software' => [
        'label' => 'Software',
        'help' => 'What people can choose. A single egg can have its own list: Eggs, the egg, Versions. Quilt, NeoForge, Forge and Spigot need an egg with their installer. PowerNukkitX is a server for Bedrock that runs with Java: people with the Minecraft for Java cannot join it.',
    ],
    'oldest' => [
        'label' => 'Oldest Minecraft version',
        'help' => 'For example 1.20.1. Older ones are not offered. Empty: all of them. Does not count for proxies and Bedrock.',
    ],
    'snapshots' => [
        'label' => 'Snapshots',
        'help' => 'Unfinished versions can be shown when somebody asks for them. They are never offered first.',
    ],
    'backup' => [
        'label' => 'Backup is switched on at the start',
        'help' => 'People can switch it off for one change. It needs a free place among the backups of the server.',
    ],
    'hours' => [
        'label' => 'Keep the lists for (hours)',
        'help' => 'So long a list is used before its source is asked again. When a source does not answer, the last list stays in use.',
    ],
    'look' => [
        'label' => 'Look for newer builds once a day',
        'help' => 'Puts a mark on the menu entry of servers that run an older build. Nothing is changed, and no server is asked.',
    ],
];
