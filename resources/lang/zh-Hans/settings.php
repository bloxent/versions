<?php

// The settings on the page Byteprint: ext-versions::settings.<key>.label and .help.
return [
    'software' => [
        'label' => '服务端软件',
        'help' => '可供选择的内容。单个 egg 可以有自己的列表：Eggs、该 egg、Versions。Quilt、NeoForge、Forge 和 Spigot 需要带有其安装程序的 egg。PowerNukkitX 是用 Java 运行的基岩版服务器，Java 版玩家无法加入。',
    ],
    'oldest' => [
        'label' => '最旧的 Minecraft 版本',
        'help' => '例如 1.20.1。更旧的版本不提供。留空表示全部。不适用于代理和 Bedrock。',
    ],
    'snapshots' => [
        'label' => '快照版本',
        'help' => '有人需要时可以显示未完成的版本，但不会优先提供。',
    ],
    'backup' => [
        'label' => '默认开启备份',
        'help' => '用户可以在某次更改时关闭。需要服务器的备份中有空位。',
    ],
    'hours' => [
        'label' => '列表保留时间（小时）',
        'help' => '列表在再次询问来源之前使用的时间。如果来源没有回应，会继续使用上一份列表。',
    ],
    'look' => [
        'label' => '每天查找一次更新的构建',
        'help' => '在运行旧构建的服务器菜单项上显示标记。不会更改任何内容，也不会询问服务器。',
    ],
];
