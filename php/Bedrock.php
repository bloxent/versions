<?php

declare(strict_types=1);

namespace Versions;

use Pterodactyl\Models\Server;
use Throwable;
use ZipArchive;

/** What is special about the Bedrock Dedicated Server of Mojang: a whole folder of files instead of one jar, and worlds in a folder of their own. */
final class Bedrock
{
    public const string PROGRAM = 'bedrock_server';

    public const string WORLDS = 'worlds';

    /** Comes with every release and is nevertheless the server's own: what is there already stays. */
    public const array OWN = ['server.properties', ...self::LISTS, 'permissions.json', self::WORLDS];

    /** Who may join, by its name of today and by the older one. An empty one never comes to lie beside a filled one of the other name. */
    public const array LISTS = ['allowlist.json', 'whitelist.json'];

    /**
     * Folders that people put their own things into. There only what the release brings is exchanged, one by one. A folder stands before those in it:
     * config/default also has the variables.json and secrets.json of the owner.
     */
    public const array SHARED = ['behavior_packs', 'resource_packs', 'config', 'config/default'];

    /** Which modules scripts of add-ons may load. */
    public const string MODULES = 'config/default/permissions.json';

    private const int MOST_FILES = 60_000;

    private const int MOST_BYTES = 3_000_000_000;

    public static function is(Server $server): bool
    {
        return self::runs($server->startup);
    }

    public static function runs(string $startup): bool
    {
        return preg_match('~(^|[\s/"\'])bedrock_server(?![\w-])~', $startup) === 1;
    }

    /** "1.26.10.4": the four numbers of a release, as in the name of its file. */
    public static function number(string $version): bool
    {
        return preg_match('/^\d{1,3}(\.\d{1,4}){3}$/D', $version) === 1;
    }

    /** The folder of the world in play, "worlds/Bedrock level". Null: a name that is none we touch. */
    public static function world(ServerFiles $files): ?string
    {
        $name = 'Bedrock level';
        if ($files->has('server.properties') && preg_match('/^[ \t]*level-name[ \t]*=(.*?)\s*$/m', $files->text('server.properties'), $found) === 1 && $found[1] !== '') {
            // "level-name = My world": without the space only when that is the folder which is there.
            $bare = ltrim($found[1]);
            $name = $files->has(self::WORLDS."/$bare") ? $bare : $found[1];
        }

        return preg_match('~^(?![. ])[^/\\\\\x00-\x1f]{1,120}$~Du', $name) === 1 ? self::WORLDS."/$name" : null;
    }

    /**
     * The same answer as World::look() gives. unseen: there are worlds, but we cannot tell which one is played, so none can be copied.
     *
     * @return array{name: string|null, layout: null, join: array{}, stale: array{}, apart: array{}, unseen: bool}
     */
    public static function look(ServerFiles $files): array
    {
        $name = self::world($files);

        $seen = $name !== null && $files->has("$name/level.dat");

        return ['name' => $seen ? $name : null, 'layout' => null, 'join' => [], 'stale' => [], 'apart' => [], 'unseen' => ! $seen && ($name === null ? $files->in(self::WORLDS) !== [] : $files->has($name))];
    }

    /** The release a world was last opened with. */
    public static function held(ServerFiles $files, ?string $world): ?string
    {
        try {
            return $world === null ? null : self::told($files->text("$world/level.dat"));
        } catch (Throwable) {
            return null;
        }
    }

    /** level.dat: numbers with their low end first, and in them a list of five whole numbers, "lastOpenedWithVersion". */
    public static function told(string $data): ?string
    {
        $sign = "\x09\x15\x00lastOpenedWithVersion\x03";
        $at = strpos($data, $sign);
        if ($at === false) {
            return null;
        }
        $said = substr($data, $at + strlen($sign), 20);
        if (strlen($said) !== 20 || ($all = unpack('V5', $said))[1] < 4) {
            return null;
        }
        $version = implode('.', array_slice($all, 1));

        return self::number($version) ? $version : null;
    }

    /**
     * Whether a program with these packs can be of that release: "vanilla_1.26.70" comes with 1.26.70 or later.
     *
     * @param  list<string>  $packs
     */
    public static function fits(string $version, array $packs): bool
    {
        foreach ($packs as $pack) {
            if (preg_match('/^vanilla_(\d+(?:\.\d+){1,2})$/D', $pack, $found) === 1 && version_compare($found[1], implode('.', array_slice(explode('.', $version), 0, 3))) > 0) {
                return false;
            }
        }

        return true;
    }

    /**
     * Looks into the archive of a release without unpacking it.
     *
     * @return array{units: list<string>, program: int, bytes: int, address: bool} units: what is exchanged, a name or one in a shared folder. program: the size
     *                                                                             of the program. address: this release wants to be told its public address
     */
    public static function inspect(string $path): array
    {
        $zip = new ZipArchive;
        throw_unless($zip->open($path, ZipArchive::RDONLY) === true, Refused::class, 'check');
        try {
            throw_if($zip->numFiles > self::MOST_FILES, Refused::class, 'check');
            [$units, $bytes] = [[], 0];
            for ($at = 0; $at < $zip->numFiles; $at++) {
                $one = $zip->statIndex($at);
                $name = $one === false ? '' : $one['name'];
                $zip->getExternalAttributesIndex($at, $system, $attributes);
                $link = $system === ZipArchive::OPSYS_UNIX && (($attributes >> 16) & 0xF000) === 0xA000;
                throw_if($link || ! self::safe($name) || ($bytes += $one['size']) > self::MOST_BYTES, Refused::class, 'check');
                $parts = explode('/', rtrim($name, '/'));
                for ($unit = array_shift($parts); in_array($unit, self::SHARED, true) && $parts !== []; $unit .= '/'.array_shift($parts));
                if (! in_array($unit, self::SHARED, true)) {
                    $units[$unit] = true;
                }
            }
            $program = $zip->statName(self::PROGRAM);
            $settings = $zip->getFromName('server.properties', 200_000);
            throw_if($program === false || $program['size'] < 1 || $settings === false || ! isset($units['behavior_packs/vanilla'], $units['resource_packs/vanilla']), Refused::class, 'check');

            return [
                'units' => array_map(strval(...), array_keys($units)), 'program' => $program['size'], 'bytes' => $bytes,
                'address' => preg_match('/^#?\s*server-public-ip=/m', $settings) === 1,
            ];
        } finally {
            $zip->close();
        }
    }

    private static function safe(string $name): bool
    {
        if ($name === '' || strlen($name) > 400 || preg_match('~[\x00-\x1f\\\\]|^/|//~', $name) === 1) {
            return false;
        }

        return array_intersect(explode('/', $name), ['.', '..', Release::ARCHIVE]) === [];
    }

    /** The list of modules of a release, with those the owner had allowed besides, and what else the owner had written there. Null: nothing to add. */
    public static function modules(string $new, string $old): ?string
    {
        [$now, $was] = [json_decode($new, true), json_decode($old, true)];
        $said = $now['allowed_modules'] ?? null;
        $had = $was['allowed_modules'] ?? null;
        if (! is_array($now) || ! is_array($said) || ! is_array($had)) {
            return null;
        }
        $more = array_filter($had, fn (mixed $one): bool => is_string($one) && preg_match('~^@?[\w./-]{1,100}$~D', $one) === 1 && ! in_array($one, $said, true));

        return $more === [] && array_diff_key($was, $now) === [] ? null : json_encode(['allowed_modules' => array_values([...$said, ...$more])] + $now + $was, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n";
    }

    /** The address players use, as far as the panel knows it. A name instead of a number says that the number beside it is not the way in. */
    public static function reachable(?string $alias, ?string $ip): ?string
    {
        $alias = trim((string) $alias);
        foreach ($alias === '' ? [$ip] : (filter_var($alias, FILTER_VALIDATE_IP) === false ? [Outside::isNumber($ip) && Outside::isPublic((string) $ip) ? $ip : null] : [$alias]) as $one) {
            if (Outside::isNumber($one) && ! in_array($one, ['0.0.0.0', '::', '::1'], true) && ! str_starts_with((string) $one, '127.')) {
                return $one;
            }
        }

        return null;
    }

    /**
     * The line that tells players of the newer releases where the server is. Null: it stays as it is.
     *
     * @return array{0: string|null, 1: bool} the new text, and whether players now know the way as far as we can tell
     */
    public static function address(string $text, ?string $address): array
    {
        if (preg_match('/^[ \t]*server-public-ip[ \t]*=[ \t]*\S/m', $text) === 1) {
            return [null, true];
        }
        if ($address === null) {
            return [null, false];
        }
        $line = "server-public-ip=$address";

        // Lines written on Windows end with one sign more.
        return [preg_match('/^[ \t]*server-public-ip[ \t]*=[ \t]*\r?$/m', $text) === 1
            ? (string) preg_replace('/^[ \t]*server-public-ip[ \t]*=[ \t]*(\r?)$/m', $line.'${1}', $text, 1)
            : "$line\n$text", true];
    }
}
