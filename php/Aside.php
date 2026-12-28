<?php

declare(strict_types=1);

namespace Versions;

/** What a person wants out of the way before a change. It is put aside, never deleted, and going back brings it again. */
final class Aside
{
    /** What somebody can choose. addons: plugins and mods with their settings. settings: what else lies in the main folder. */
    public const array KINDS = ['addons', 'settings'];

    /** Stays in any case: what the server is to its players, what a person has said yes to, and what belongs to other extensions. */
    private const array STAYS = ['server.properties', 'eula.txt', 'whitelist.json', 'allowlist.json', 'ops.json', 'permissions.json', 'banned-players.json', 'banned-ips.json', 'white-list.txt',
        'usercache.json', 'server-icon.png', 'velocity.toml', 'forwarding.secret', 'libraries', 'versions', 'cache', 'bundler'];

    /** Read by a server for the other Minecraft too, which writes them anew in its own way. For such a move only. */
    public const array SHARED = ['server.properties', 'whitelist.json', 'allowlist.json', 'ops.json', 'permissions.json', 'banned-players.json', 'banned-ips.json', 'white-list.txt', 'ops.txt', 'usercache.json'];

    private const int MOST = 400;

    /**
     * @param  list<string>  $clean
     * @return list<string> names in the main folder
     */
    public static function list(ServerFiles $files, array $clean, ?string $jar): array
    {
        $root = array_map(strval(...), array_keys($files->in('/')));
        $found = array_values(array_filter(['plugins', 'mods'], fn (string $name): bool => in_array('addons', $clean, true) && in_array($name, $root, true)));
        if (in_array('settings', $clean, true)) {
            foreach (array_slice($root, 0, self::MOST) as $name) {
                if (self::settles($name, $jar) && ! self::holdsWorld($files, $name)) {
                    $found[] = $name;
                }
            }
        }
        if (in_array('shared', $clean, true)) {
            array_push($found, ...array_diff(array_intersect(self::SHARED, $root), $found));
        }

        return $found;
    }

    private static function settles(string $name, ?string $jar): bool
    {
        // Hidden ones belong to the panel, to us and to others; archives are somebody's own copies; the server file is swapped by the change itself.
        return $name !== $jar && ! str_starts_with($name, '.') && ! in_array($name, [...self::STAYS, 'plugins', 'mods'], true)
            && preg_match('/\.(jar|zip|gz|tgz|7z|rar|zst)$|_(before|after)_\d+$|^crash-reports$|^logs$/i', $name) !== 1;
    }

    private static function holdsWorld(ServerFiles $files, string $name): bool
    {
        if (str_contains($name, '.') && preg_match('/\.(json|ya?ml|toml|properties|txt|conf|cfg|ini|sh)$/i', $name) === 1) {
            return false;
        }
        $in = $files->in("/$name");

        // The Nether beside a world has no level.dat of its own in every version.
        return isset($in['level.dat']) || isset($in['region']) || isset($in['DIM-1']) || isset($in['DIM1']) || isset($in['db']) || $name === 'worlds';
    }
}
