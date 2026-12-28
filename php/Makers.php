<?php

declare(strict_types=1);

namespace Versions;

use RuntimeException;

/**
 * The software of smaller teams, each from the place where its own makers put it. Every build comes with its file and with the sum its makers publish;
 * only Pufferfish publishes none, and that is said before the change (hash null).
 */
final readonly class Makers
{
    public const array IDS = ['bungeecord', 'pufferfish', 'leaves', 'sponge', 'youer', 'arclight', 'arclightforge', 'arclightfabric', 'spigot', 'powernukkitx', 'pocketmine'];

    /** Their files lie there, also after being sent on. */
    public const array HOSTS = ['github.com', 'release-assets.githubusercontent.com', 'objects.githubusercontent.com', 'ci.pufferfish.host', 'api.leavesmc.org', 'repo.spongepowered.org'];

    private const string SPONGE = 'https://dl-api.spongepowered.org/v2/groups/org.spongepowered/artifacts/spongevanilla';

    private const string PUFFERFISH = 'https://ci.pufferfish.host';

    private const string LEAVES = 'https://api.leavesmc.org/v2/projects/leaves';

    private const string YOUER = 'https://api.mohistmc.com/project/youer/';

    private const int BUILDS = 60;

    public function __construct(private Shelf $shelf) {}

    /** @return list<array{id: string, stable: bool, java: int|null}> newest first */
    public function versions(string $software): array
    {
        $ids = match ($software) {
            'sponge' => array_filter(Outside::json(self::SPONGE)['tags']['minecraft'], fn (mixed $id): bool => (Minecraft::compare((string) $id, '1.16.5') ?? 1) >= 0),
            'leaves' => array_reverse(Outside::json(self::LEAVES)['versions']),
            'spigot' => self::spigot(Outside::read('https://hub.spigotmc.org/versions/')),
            'youer' => array_filter(self::sorted(array_column(Outside::json(self::YOUER.'versions'), 'name')), fn (string $id): bool => $this->builds('youer', $id) !== []),
            default => array_keys($this->all($software)),
        };
        // PocketMine and PowerNukkitX have a Java or a PHP of their own; BungeeCord says 17 in its jar.
        $java = match ($software) {
            'bungeecord' => 17, 'powernukkitx' => 21, default => null
        };

        return array_map(fn (mixed $id): array => ['id' => (string) $id, 'stable' => Minecraft::isStable((string) $id), 'java' => $java], array_values($ids));
    }

    /** @return list<array<string, mixed>> newest first */
    public function builds(string $software, string $version): array
    {
        return match ($software) {
            // Its makers let nobody hand on the finished jar: the script of the egg builds it on the server from their own BuildTools.
            'spigot' => [['id' => $version, 'at' => null, 'channel' => 'stable', 'changes' => []]],
            'leaves' => $this->shelf->get("leaves.$version", fn (): array => self::leaves($version, Outside::json(self::LEAVES.'/versions/'.rawurlencode($version).'/builds')['builds'])),
            'youer' => $this->shelf->get("youer.$version", fn (): array => self::youer($version, Outside::json(self::YOUER.rawurlencode($version).'/builds'))),
            'sponge' => $this->shelf->get("sponge.$version", fn (): array => self::sponge(Outside::json(self::SPONGE.'/versions?limit='.self::BUILDS.'&tags='.rawurlencode("minecraft:$version"))['artifacts'])),
            default => $this->all($software)[$version] ?? [],
        };
    }

    /** The Minecraft of the newest build Sponge recommends. */
    public function recommended(): string
    {
        return (string) (array_first(Outside::json(self::SPONGE.'/versions?recommended=true&limit=1')['artifacts'])['tagValues']['minecraft'] ?? '');
    }

    /** @return array{url: string, size: int|null, algo: string|null, hash: string|null} */
    public function file(string $software, string $version, string $build): array
    {
        if ($software === 'sponge') {
            return $this->shelf->get("sponge.file.$build", fn (): array => self::spongeFile(Outside::json(self::SPONGE.'/versions/'.rawurlencode($build))), 30 * 86400);
        }

        return array_column($this->builds($software, $version), 'file', 'id')[$build] ?? throw new Refused('gone');
    }

    /** What the sum of a file says about it, for files that do not say it themselves. @return array{string, string}|null version and build */
    public function bySum(string $software, string $sum): ?array
    {
        foreach ($this->all($software) as $version => $builds) {
            foreach ($builds as $build) {
                if (($build['file']['hash'] ?? null) === $sum) {
                    return [(string) $version, $build['id']];
                }
            }
        }

        return null;
    }

    /** Everything one answer tells at once. @return array<string, list<array<string, mixed>>> version => builds */
    private function all(string $software): array
    {
        return $this->shelf->get("$software.all", fn (): array => match ($software) {
            'pufferfish' => self::pufferfish(...self::pufferfishJobs()),
            'arclight', 'arclightforge', 'arclightfabric' => self::arclight(['arclight' => 'neoforge', 'arclightforge' => 'forge', 'arclightfabric' => 'fabric'][$software], $this->releases('IzzelAliz/Arclight')),
            // One release for each build or version, and one file in it.
            'bungeecord' => self::single($this->releases('SpigotMC/BungeeCord'), '~^build/b(\d+)$~', 'BungeeCord.jar'),
            'powernukkitx' => self::single($this->releases('PowerNukkitX/PowerNukkitX'), '~^(\d+\.\d+\.\d+)$~', 'powernukkitx.jar'),
            'pocketmine' => self::single($this->releases('pmmp/PocketMine-MP'), '~^(\d+\.\d+\.\d+)$~', 'PocketMine-MP.phar'),
            default => throw new RuntimeException("Nobody knows where $software comes from."),
        });
    }

    /** Several of the list come from one answer: GitHub answers only sixty times an hour without a key. @return array<mixed> */
    private function releases(string $of): array
    {
        return $this->shelf->get("releases.$of", fn (): array => array_map(fn (array $one): array => [
            'tag' => (string) $one['tag_name'], 'at' => $one['published_at'], 'early' => (bool) $one['prerelease'],
            'files' => array_map(fn (array $file): array => ['name' => (string) $file['name'], 'url' => (string) $file['browser_download_url'], 'size' => (int) $file['size'], 'sum' => (string) ($file['digest'] ?? '')], $one['assets']),
        ], array_values(array_filter(Outside::json("https://api.github.com/repos/$of/releases?per_page=".self::BUILDS, 25), fn (array $one): bool => ! $one['draft']))));
    }

    /** @param array<string, mixed> $file */
    private static function signed(array $file): ?array
    {
        return preg_match('/^sha256:([0-9a-f]{64})$/D', $file['sum'], $sum) === 1 ? ['url' => $file['url'], 'size' => $file['size'], 'algo' => 'sha256', 'hash' => $sum[1]] : null;
    }

    /** Older releases of GitHub have no sum and are left out. @param array<mixed> $releases @return array<string, list<array<string, mixed>>> */
    public static function single(array $releases, string $tag, string $name): array
    {
        $all = [];
        foreach ($releases as $one) {
            $file = array_find($one['files'], fn (array $file): bool => $file['name'] === $name);
            if (preg_match($tag, $one['tag'], $id) === 1 && $file !== null && ($file = self::signed($file)) !== null) {
                $all[$id[1]] = [['id' => $id[1], 'at' => $one['at'], 'channel' => $one['early'] ? 'beta' : 'stable', 'changes' => [], 'file' => $file]];
            }
        }
        uksort($all, fn (string|int $a, string|int $b): int => version_compare((string) $b, (string) $a));

        return $all;
    }

    /** arclight-neoforge-1.21.1-1.0.1-8ec9529.jar @param array<mixed> $releases @return array<string, list<array<string, mixed>>> */
    public static function arclight(string $loader, array $releases): array
    {
        $all = [];
        foreach ($releases as $one) {
            foreach ($one['files'] as $file) {
                if (preg_match('/^arclight-'.$loader.'-(\d+(?:\.\d+)+)-(.+)\.jar$/', $file['name'], $name) === 1 && ($signed = self::signed($file)) !== null) {
                    $all[$name[1]][] = ['id' => $name[2], 'at' => $one['at'], 'channel' => $one['early'] ? 'beta' : 'stable', 'changes' => [], 'file' => $signed];
                }
            }
        }
        uksort($all, fn (string|int $a, string|int $b): int => version_compare((string) $b, (string) $a));

        return $all;
    }

    /** @return list<array<mixed>> one answer for each line of Minecraft */
    private static function pufferfishJobs(): array
    {
        $names = array_filter(array_column(Outside::json(self::PUFFERFISH.'/api/json?tree=jobs%5Bname%5D')['jobs'], 'name'), fn (string $name): bool => preg_match('/^Pufferfish-\d+\.\d+$/D', $name) === 1);

        return array_map(fn (string $name): array => ['job' => $name] + Outside::json(self::PUFFERFISH."/job/$name/api/json?tree=builds%5Bnumber,timestamp,result,artifacts%5BfileName,relativePath%5D,changeSets%5Bitems%5Bmsg%5D%5D%5D%7B0,40%7D", 25), array_slice(array_values($names), 0, 12));
    }

    /** @param array<mixed> ...$jobs @return array<string, list<array<string, mixed>>> */
    public static function pufferfish(array ...$jobs): array
    {
        $all = [];
        foreach ($jobs as $job) {
            foreach ($job['builds'] ?? [] as $build) {
                $file = array_find($build['artifacts'] ?? [], fn (array $one): bool => preg_match('/^pufferfish-paperclip-(\d+(?:\.\d+)+)-R[\w.-]+\.jar$/', $one['fileName']) === 1);
                if (($build['result'] ?? '') !== 'SUCCESS' || $file === null || preg_match('~^[\w./-]+$~D', $file['relativePath']) !== 1) {
                    continue;
                }
                preg_match('/^pufferfish-paperclip-(\d+(?:\.\d+)+)-/', $file['fileName'], $name);
                $all[$name[1]][] = [
                    'id' => (string) $build['number'], 'at' => date(DATE_ATOM, intdiv((int) $build['timestamp'], 1000)), 'channel' => 'stable',
                    'changes' => array_merge([], ...array_map(fn (array $set): array => array_merge([], ...array_map(fn (array $one): array => Sources::changes((string) $one['msg']), $set['items'] ?? [])), $build['changeSets'] ?? [])),
                    'file' => ['url' => self::PUFFERFISH."/job/{$job['job']}/{$build['number']}/artifact/{$file['relativePath']}", 'size' => null, 'algo' => null, 'hash' => null],
                ];
            }
        }
        uksort($all, fn (string|int $a, string|int $b): int => version_compare((string) $b, (string) $a));

        return $all;
    }

    /** @param array<mixed> $builds oldest first @return list<array<string, mixed>> */
    public static function leaves(string $version, array $builds): array
    {
        $all = [];
        foreach (array_slice(array_reverse($builds), 0, self::BUILDS) as $build) {
            $file = $build['downloads']['application'] ?? null;
            if ($file !== null && preg_match('/^[\w.-]+\.jar$/D', $file['name']) === 1) {
                $all[] = [
                    'id' => (string) $build['build'], 'at' => $build['time'], 'channel' => $build['channel'] === 'default' ? 'stable' : 'beta',
                    'changes' => array_merge([], ...array_map(fn (array $one): array => Sources::changes((string) $one['summary']), $build['changes'] ?? [])),
                    'file' => ['url' => self::LEAVES.'/versions/'.rawurlencode($version)."/builds/{$build['build']}/downloads/{$file['name']}", 'size' => null, 'algo' => 'sha256', 'hash' => $file['sha256']],
                ];
            }
        }

        return $all;
    }

    /** @param array<mixed> $builds @return list<array<string, mixed>> */
    public static function youer(string $version, array $builds): array
    {
        return array_map(fn (array $one): array => [
            'id' => (string) $one['id'], 'at' => $one['build_date'], 'channel' => 'stable', 'changes' => Sources::changes($one['commit']['changelog'] ?? ''),
            'file' => ['url' => self::YOUER.rawurlencode($version)."/builds/{$one['id']}/download", 'size' => null, 'algo' => 'sha256', 'hash' => $one['file_sha256']],
        ], array_slice($builds, 0, self::BUILDS));
    }

    /** @param array<string, array<string, mixed>> $artifacts @return list<array<string, mixed>> */
    public static function sponge(array $artifacts): array
    {
        return array_map(fn (string $id): array => ['id' => $id, 'at' => null, 'channel' => $artifacts[$id]['recommended'] ? 'stable' : 'beta', 'changes' => []], array_map(strval(...), array_keys($artifacts)));
    }

    /** @param array<mixed> $answer @return array{url: string, size: null, algo: string, hash: string} */
    public static function spongeFile(array $answer): array
    {
        $file = array_find($answer['assets'] ?? [], fn (array $one): bool => $one['classifier'] === 'universal' && $one['extension'] === 'jar') ?? throw new RuntimeException('Sponge names no server file for this build.');

        return ['url' => $file['downloadUrl'], 'size' => null, 'algo' => 'sha1', 'hash' => strtolower($file['sha1'])];
    }

    /** The releases BuildTools knows, from the list its own site shows. @return list<string> */
    public static function spigot(string $page): array
    {
        preg_match_all('~href="(\d+\.\d+(?:\.\d+)?)\.json"~', $page, $found);

        return self::sorted(array_values(array_unique($found[1])));
    }

    /** Whether the script of an egg brings its own Java and none of them is new enough to build this. A script that names none is left to try. */
    public static function tooNew(string $script, int $needs): bool
    {
        preg_match_all('~temurin(\d{1,2})-binaries~', $script, $found);

        return $found[1] !== [] && max(array_map(intval(...), $found[1])) < $needs;
    }

    /** @param array<mixed> $ids @return list<string> newest first */
    private static function sorted(array $ids): array
    {
        $ids = array_map(strval(...), $ids);
        usort($ids, fn (string $a, string $b): int => version_compare($b, $a));

        return $ids;
    }
}
