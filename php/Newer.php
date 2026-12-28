<?php

declare(strict_types=1);

namespace Versions;

use Illuminate\Support\Facades\Cache;
use Pterodactyl\Models\Server;

/** Is there something newer than what runs? Only finished builds count, and nothing is ever changed because of it. */
final readonly class Newer
{
    /** Every build of these is a version of its own, and a newer one is no other Minecraft. */
    private const array PLAIN = ['bungeecord', 'powernukkitx', 'pocketmine'];

    public function __construct(private Sources $sources) {}

    /**
     * build: a newer finished build of the same version. version: a newer finished version, told apart because a world goes only one way.
     *
     * @return array{build: string|null, version: string|null, of: string} of: the version the newer build belongs to
     */
    public function than(string $software, string $version, ?string $build): array
    {
        $suggest = $this->sources->suggest($software);
        $order = $suggest === null || $suggest === $version ? 0 : ($this->order($software, $suggest, $version) ?? 0);

        if (in_array($software, self::PLAIN, true)) {
            return ['build' => $order > 0 ? $suggest : null, 'version' => null, 'of' => $suggest ?? $version];
        }

        return ['build' => $build === null ? null : $this->build($software, $version, $build), 'version' => $order > 0 ? $suggest : null, 'of' => $version];
    }

    private function build(string $software, string $version, string $build): ?string
    {
        if ($this->sources->finished($software, $version) === null) {
            return null;
        }
        $builds = $this->sources->builds($software, $version);
        $at = array_search($build, array_column($builds, 'id'), true);
        // Fabric names the build it recommends first, whatever its number is.
        $best = array_find_key($builds, fn (array $one): bool => $one['channel'] === 'stable');

        return $at === false || $best === null || $best >= $at ? null : $builds[$best]['id'];
    }

    private function order(string $software, string $new, string $now): ?int
    {
        // By their place in the list of the makers, newest first. Only the owner's own list has no order of its own.
        $places = array_flip(array_column($this->sources->versions($software), 'id'));

        return isset($places[$new], $places[$now]) ? $places[$now] <=> $places[$new] : null;
    }

    public static function keep(int $server, bool $there): void
    {
        $there ? Cache::put("versions:news:$server", true, 3 * 86400) : Cache::forget("versions:news:$server");
    }

    public static function known(Server $server): bool
    {
        return Cache::has("versions:news:$server->id");
    }
}
