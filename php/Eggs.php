<?php

declare(strict_types=1);

namespace Versions;

use Illuminate\Support\Collection;
use Pterodactyl\Models\Egg;
use Pterodactyl\Models\Server;
use Pterodactyl\Services\Extensions\ExtensionSettings;

/** What the eggs of this panel can do, and what their owner allows. */
final class Eggs
{
    /** Variables that say which software an install script fetches. */
    private const array SIGNS = ['NEOFORGE_VERSION' => 'neoforge', 'FORGE_VERSION' => 'forge', 'FABRIC_VERSION' => 'fabric', 'VELOCITY_VERSION' => 'velocity', 'VANILLA_VERSION' => 'vanilla', 'BEDROCK_VERSION' => 'bedrock'];

    /** PocketMine is started by its own PHP. */
    private const string PHAR = '~(?:^|[\s/])(PocketMine-MP\.phar)(?=\s|$)~';

    /** @var array<int, array{software: list<string>, target: list<string>}>|null */
    private ?array $fields = null;

    /** @var Collection<int, Egg>|null */
    private ?Collection $all = null;

    /** For one answer that asks about every software: reads every egg once. Not for longer, because the owner may change one at any time. */
    public static function once(): self
    {
        $eggs = new self;
        $eggs->fields = [];

        return $eggs;
    }

    /** @return list<string> the software offered to servers with this egg */
    public function offered(Egg $egg): array
    {
        $all = (array) (new ExtensionSettings('versions'))->get('software', Software::usual());
        $own = $this->fields($egg)['software'];

        // The servers for Bedrock cannot open the worlds of the others, and the eggs of these two start one program only, so neither is offered in place of another.
        $kind = $this->kind($egg);
        $may = fn (string $id): bool => match ($id) {
            'bedrock' => $kind === 'bedrock',
            'pocketmine' => $kind === 'pocketmine',
            default => ! in_array($kind, ['bedrock', 'pocketmine'], true),
        };

        return array_values(array_filter([...array_intersect(Software::ids(), $own ?: $all), ...Own::offered()], $may));
    }

    /**
     * What this server may be given: what its egg offers, and of that what Plans allows. Both hold.
     *
     * @return list<string>
     */
    public function allowed(Server $server): array
    {
        $plan = (array) Allowed::limit($server, 'software', [...Software::ids(), 'own']);

        return array_values(array_filter($this->offered($server->egg), fn (string $id): bool => in_array(Software::isOwn($id) ? 'own' : $id, $plan, true)));
    }

    /** @return array{software: list<string>, target: list<string>} */
    public function fields(Egg $egg): array
    {
        if (isset($this->fields[$egg->id])) {
            return $this->fields[$egg->id];
        }
        $stored = (new ExtensionSettings('versions'))->fields($egg);
        $list = fn (string $key): array => array_values(array_intersect(Software::ids(), (array) $stored->get($key, [])));

        $found = ['software' => $list('software'), 'target' => $list('target')];
        if ($this->fields !== null) {
            $this->fields[$egg->id] = $found;
        }

        return $found;
    }

    /** Which software the install script of an egg fetches, as far as its variables and its name tell. */
    public function installs(Egg $egg): ?string
    {
        $names = $egg->variables->pluck('env_variable')->all();
        foreach (self::SIGNS as $sign => $software) {
            if (in_array($sign, $names, true)) {
                return $software;
            }
        }
        if (Bedrock::runs((string) $egg->startup)) {
            return 'bedrock';
        }
        if (preg_match(self::PHAR, (string) $egg->startup) === 1) {
            return 'pocketmine';
        }
        // Many eggs have a variable of this name, but only this one says so in its own.
        if (stripos($egg->name, 'spigot') !== false && in_array('DL_VERSION', $names, true)) {
            return 'spigot';
        }
        // "NeoForge" also holds "forge", "Purpur (Paper)" also "paper": the more special name comes first.
        foreach (['arclight', 'youer', 'neoforge', 'forge', 'quilt', 'fabric', 'mohist', 'folia', 'purpur', 'pufferfish', 'leaves', 'velocity', 'waterfall', 'bungeecord', 'paper', 'powernukkitx', 'vanilla'] as $software) {
            if (stripos($egg->name, $software) !== false) {
                return $software;
            }
        }

        return null;
    }

    public function kind(Egg $egg): string
    {
        if (Bedrock::runs((string) $egg->startup)) {
            return 'bedrock';
        }
        if (preg_match(self::PHAR, (string) $egg->startup) === 1) {
            return 'pocketmine';
        }
        $files = (string) $egg->inherit_config_files;
        if (str_contains($files, 'server.properties')) {
            return 'game';
        }

        return str_contains($files, 'velocity.toml') || str_contains($files, 'config.yml') || preg_match('/velocity|waterfall|bungee|proxy/i', (string) $egg->name) === 1 ? 'proxy' : 'game';
    }

    /**
     * The file a start command runs: "java -jar {{SERVER_JARFILE}}" with the variables of the server or, without one, the values the egg starts with.
     * Null when it does not run a jar in the main folder.
     */
    public function jar(string $startup, Egg $egg, ?Server $server = null): ?string
    {
        if (preg_match(self::PHAR, $startup, $found) === 1) {
            return $found[1];
        }
        if (! preg_match('/(?:^|[\s"\'])-jar\s+["\']?([^\s"\']+\.jar|\{\{[^}]+\}\}(?:\.jar)?)/', $startup, $found)) {
            return null;
        }
        $values = [];
        foreach ($server === null ? $egg->variables : $server->resolvedVariables() as $variable) {
            $values['{{'.$variable->env_variable.'}}'] = (string) ($variable->server_value ?? $variable->default_value);
        }
        $jar = preg_replace('~^\./~', '', strtr(preg_replace(['/\{\{\s*(?:server\.build\.env\.|env\.)?/', '/\s*\}\}/'], ['{{', '}}'], $found[1]), $values));

        return preg_match('/^[\w\d][\w\d.+ -]*\.jar$/D', $jar) ? $jar : null;
    }

    /** Whether a server with this egg can run the software as it is. */
    public function fits(Egg $egg, string $startup, Software $software): bool
    {
        if ($software->way === 'egg') {
            return $this->installs($egg) === $software->id;
        }
        if ($software->way === 'zip') {
            return Bedrock::runs($startup);
        }

        // PowerNukkitX is one more jar for the same Java and the same settings file.
        return $this->kind($egg) === ($software->kind === 'nukkit' ? 'game' : $software->kind) && $this->jar($startup, $egg) !== null;
    }

    /** The egg the owner allows for a software, when the server has to or may move to one. */
    public function forSoftware(Software $software, Egg $current): ?Egg
    {
        if (in_array($software->id, $this->fields($current)['target'], true) && $this->fits($current, (string) $current->startup, $software)) {
            return null;
        }

        return $this->all()->first(fn (Egg $egg): bool => $egg->id !== $current->id
            && $this->fits($egg, (string) $egg->startup, $software)
            && in_array($software->id, $this->fields($egg)['target'], true));
    }

    private function all(): Collection
    {
        $all = $this->all ?? Egg::query()->with('variables')->orderBy('id')->get()->toBase();
        $this->all = $this->fields === null ? null : $all;

        return $all;
    }

    /** Whether any egg of this panel can run a software, allowed or not. */
    public function some(Software $software): bool
    {
        return $this->all()->contains(fn (Egg $egg): bool => $this->fits($egg, (string) $egg->startup, $software));
    }

    /**
     * The variables that name the version, so that the install script fetches the same again. Only those a person may change, and only values the egg accepts.
     *
     * @return array<string, string> name => value
     */
    public function versionVariables(Egg $egg, Software $software, string $version, string $build, bool $finished = true): array
    {
        if ($this->installs($egg) !== $software->id) {
            return [];
        }
        $wanted = ['MINECRAFT_VERSION' => $version, 'MC_VERSION' => $version, 'VANILLA_VERSION' => $version, 'VELOCITY_VERSION' => $version, 'DL_VERSION' => $version] + match ($software->id) {
            'forge' => ['FORGE_VERSION' => $build],
            'neoforge' => ['NEOFORGE_VERSION' => $build],
            'fabric' => ['LOADER_VERSION' => $build],
            // The scripts of the usual eggs look in the folder of the finished releases only.
            'bedrock' => $finished ? ['BEDROCK_VERSION' => $build] : [],
            // An address in here goes before the version: the script would fetch that instead of building.
            'spigot' => ['DL_PATH' => ''],
            default => ['BUILD_NUMBER' => $build],
        };
        $set = [];
        foreach ($egg->variables as $variable) {
            $value = $wanted[$variable->env_variable] ?? null;
            if ($value !== null && $variable->user_editable && validator(['value' => $value], ['value' => $variable->rules])->passes()) {
                $set[$variable->env_variable] = $value;
            }
        }

        return $set;
    }
}
