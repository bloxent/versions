<?php

declare(strict_types=1);

namespace Versions;

/** What can be put on a server, and how it gets there. */
final class Software
{
    /**
     * kind:   "game" is a server with worlds, "proxy" stands in front of several, "bedrock" is the other Minecraft, which shares nothing with Java.
     *         "nukkit" and "pocketmine" are servers for Bedrock by others, with worlds in a folder of their own: the one starts with Java, the other with its own PHP.
     * loads:  the folders it loads add-ons from.
     * way:    "jar" is one file that is swapped. "zip" is a whole folder of files that are swapped. "egg" has an installer that runs code, so only the egg's own install script does it.
     * eula:   asks for a yes to Mojang's licence on its first start.
     */
    private const array ALL = [
        'paper' => ['name' => 'Paper', 'kind' => 'game', 'loads' => ['plugins'], 'way' => 'jar', 'eula' => true],
        'purpur' => ['name' => 'Purpur', 'kind' => 'game', 'loads' => ['plugins'], 'way' => 'jar', 'eula' => true],
        'folia' => ['name' => 'Folia', 'kind' => 'game', 'loads' => ['plugins'], 'way' => 'jar', 'eula' => true],
        'vanilla' => ['name' => 'Vanilla', 'kind' => 'game', 'loads' => [], 'way' => 'jar', 'eula' => true],
        'fabric' => ['name' => 'Fabric', 'kind' => 'game', 'loads' => ['mods'], 'way' => 'jar', 'eula' => true],
        'quilt' => ['name' => 'Quilt', 'kind' => 'game', 'loads' => ['mods'], 'way' => 'egg', 'eula' => true],
        'neoforge' => ['name' => 'NeoForge', 'kind' => 'game', 'loads' => ['mods'], 'way' => 'egg', 'eula' => true],
        'forge' => ['name' => 'Forge', 'kind' => 'game', 'loads' => ['mods'], 'way' => 'egg', 'eula' => true],
        'mohist' => ['name' => 'Mohist', 'kind' => 'game', 'loads' => ['mods', 'plugins'], 'way' => 'jar', 'eula' => true],
        'pufferfish' => ['name' => 'Pufferfish', 'kind' => 'game', 'loads' => ['plugins'], 'way' => 'jar', 'eula' => true],
        'leaves' => ['name' => 'Leaves', 'kind' => 'game', 'loads' => ['plugins'], 'way' => 'jar', 'eula' => true],
        'spigot' => ['name' => 'Spigot', 'kind' => 'game', 'loads' => ['plugins'], 'way' => 'egg', 'eula' => true],
        'sponge' => ['name' => 'Sponge', 'kind' => 'game', 'loads' => ['mods'], 'way' => 'jar', 'eula' => true],
        'youer' => ['name' => 'Youer', 'kind' => 'game', 'loads' => ['mods', 'plugins'], 'way' => 'jar', 'eula' => true],
        'arclight' => ['name' => 'Arclight NeoForge', 'kind' => 'game', 'loads' => ['mods', 'plugins'], 'way' => 'jar', 'eula' => true],
        'arclightforge' => ['name' => 'Arclight Forge', 'kind' => 'game', 'loads' => ['mods', 'plugins'], 'way' => 'jar', 'eula' => true],
        'arclightfabric' => ['name' => 'Arclight Fabric', 'kind' => 'game', 'loads' => ['mods', 'plugins'], 'way' => 'jar', 'eula' => true],
        'velocity' => ['name' => 'Velocity', 'kind' => 'proxy', 'loads' => ['plugins'], 'way' => 'jar', 'eula' => false],
        'waterfall' => ['name' => 'Waterfall', 'kind' => 'proxy', 'loads' => ['plugins'], 'way' => 'jar', 'eula' => false],
        'bungeecord' => ['name' => 'BungeeCord', 'kind' => 'proxy', 'loads' => ['plugins'], 'way' => 'jar', 'eula' => false],
        // Mojang's licence is asked for before the download, not at the first start.
        'bedrock' => ['name' => 'Bedrock Dedicated Server', 'kind' => 'bedrock', 'loads' => [], 'way' => 'zip', 'eula' => false],
        'powernukkitx' => ['name' => 'PowerNukkitX', 'kind' => 'nukkit', 'loads' => ['plugins'], 'way' => 'jar', 'eula' => false],
        'pocketmine' => ['name' => 'PocketMine-MP', 'kind' => 'pocketmine', 'loads' => ['plugins'], 'way' => 'jar', 'eula' => false],
    ];

    /** Offered only when the owner ticks it: with it nobody can join any more who plays the Minecraft for Java. */
    private const array ASKED = ['powernukkitx'];

    /** The loader whose mods a hybrid takes. */
    private const array MODS = ['mohist' => 'forge', 'youer' => 'neoforge', 'arclight' => 'neoforge', 'arclightforge' => 'forge', 'arclightfabric' => 'fabric'];

    /** Add-ons made for one of a group usually work on the others of it. Purpur, Pufferfish and Leaves are built on Paper, Quilt on Fabric, Waterfall on BungeeCord. */
    private const array GROUPS = [['paper', 'purpur', 'pufferfish', 'leaves'], ['fabric', 'quilt'], ['bungeecord', 'waterfall']];

    private function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly string $kind,
        /** @var list<string> */
        public readonly array $loads,
        public readonly string $way,
        public readonly bool $eula,
    ) {}

    public static function find(?string $id): ?self
    {
        $one = self::ALL[$id ?? ''] ?? Own::known()[$id ?? ''] ?? null;

        return $one === null ? null : new self((string) $id, ...array_intersect_key($one, array_flip(['name', 'kind', 'loads', 'way', 'eula'])));
    }

    public static function isOwn(string $id): bool
    {
        return ! isset(self::ALL[$id]);
    }

    /** Ours and that of the owner. @return list<string> */
    public static function every(): array
    {
        return [...self::ids(), ...array_map(strval(...), array_keys(Own::known()))];
    }

    /** What is offered as long as the owner has said nothing. @return list<string> */
    public static function usual(): array
    {
        return array_values(array_diff(self::ids(), self::ASKED));
    }

    /** @return list<string> */
    public static function ids(): array
    {
        return array_keys(self::ALL);
    }

    /** @return list<array{value: string, label: string}> */
    public static function options(): array
    {
        return array_map(fn (string $id): array => ['value' => $id, 'label' => self::ALL[$id]['name']], self::ids());
    }

    /**
     * What becomes of the add-ons in one folder when the server moves from one software to another.
     *
     * @return 'same'|'maybe'|'lost'
     */
    public static function addons(string $folder, ?self $from, self $to): string
    {
        if (! in_array($folder, $to->loads, true) || ($from !== null && $from->kind !== $to->kind)) {
            return 'lost';
        }
        if ($from === null) {
            return 'maybe';
        }
        if ($from->id === $to->id) {
            return 'same';
        }
        foreach (self::GROUPS as $group) {
            if (in_array($from->id, $group, true) && in_array($to->id, $group, true)) {
                return 'same';
            }
        }
        // Plugins stay plugins on Folia and the hybrids, though many do not run there. Mods and proxy plugins are made for one software.
        if ($folder === 'plugins' && $to->kind === 'game') {
            return 'maybe';
        }

        [$was, $will] = [self::MODS[$from->id] ?? $from->id, self::MODS[$to->id] ?? $to->id];

        return $folder === 'mods' && $was === $will ? 'maybe' : 'lost';
    }
}
