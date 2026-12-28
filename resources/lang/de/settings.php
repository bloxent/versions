<?php

// The settings on the page Byteprint: ext-versions::settings.<key>.label and .help.
return [
    'software' => [
        'label' => 'Software',
        'help' => 'Was man wählen kann. Ein einzelnes Egg kann eine eigene Liste haben: Eggs, das Egg, Versions. Quilt, NeoForge, Forge und Spigot brauchen ein Egg mit ihrem Installer. PowerNukkitX ist ein Server für Bedrock, der mit Java läuft: Wer das Minecraft für Java hat, kann nicht beitreten.',
    ],
    'oldest' => [
        'label' => 'Älteste Minecraft-Version',
        'help' => 'Zum Beispiel 1.20.1. Ältere werden nicht angeboten. Leer: alle. Gilt nicht für Proxys und Bedrock.',
    ],
    'snapshots' => [
        'label' => 'Snapshots',
        'help' => 'Unfertige Versionen lassen sich auf Wunsch einblenden. Sie stehen nie an erster Stelle.',
    ],
    'backup' => [
        'label' => 'Backup ist anfangs eingeschaltet',
        'help' => 'Man kann es für eine einzelne Änderung ausschalten. Es braucht einen freien Platz unter den Backups des Servers.',
    ],
    'hours' => [
        'label' => 'Listen behalten für (Stunden)',
        'help' => 'So lange wird eine Liste genutzt, bevor ihre Quelle neu gefragt wird. Antwortet eine Quelle nicht, bleibt die letzte Liste in Gebrauch.',
    ],
    'look' => [
        'label' => 'Einmal am Tag nach neueren Builds sehen',
        'help' => 'Setzt eine Marke an den Menüeintrag von Servern mit älterem Build. Nichts wird geändert und kein Server gefragt.',
    ],
];
