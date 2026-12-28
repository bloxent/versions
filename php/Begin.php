<?php

declare(strict_types=1);

namespace Versions;

use Illuminate\Support\Facades\DB;
use Pterodactyl\Models\Egg;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\ServerVariable;
use Pterodactyl\Models\User;
use Pterodactyl\Services\Extensions\ExtensionSettings;

/** Starts a change: for the page and for other extensions, with the same checks. */
final class Begin
{
    public function __construct(
        private readonly Sources $sources,
        private readonly Eggs $eggs,
        private readonly Plan $plan,
    ) {}

    /** What the owner does not offer cannot be asked for by its address either. */
    public function offered(Server $server, string $software, ?string $version = null): void
    {
        throw_unless(in_array($software, $this->eggs->allowed($server), true), Refused::class, 'gone');
        if ($version !== null) {
            $stable = $this->sources->finished($software, $version);
            throw_if($stable === null || (! $stable && ! $this->snapshots($server)) || ! $this->newEnough($software, $version), Refused::class, 'gone');
        }
    }

    /** Unfinished versions: the setting of the panel and the plan of this server both have to allow them. */
    public function snapshots(Server $server): bool
    {
        return self::setting('snapshots', true) && Allowed::limit($server, 'experimental', true);
    }

    public function newEnough(string $software, string $version): bool
    {
        $oldest = (string) self::setting('oldest', '');

        return $oldest === '' || Software::find($software)->kind !== 'game' || ($this->sources->compare($version, $oldest) ?? 0) >= 0;
    }

    public static function setting(string $key, mixed $default): mixed
    {
        return (new ExtensionSettings('versions'))->get($key, $default) ?? $default;
    }

    /**
     * bring: let Market bring the plugins and mods that have a fitting version. quiet: switch off those that have none. guard: take the change back by itself when the
     * server does not start with it. clean: what is put aside before (Aside::KINDS). image: an image of the egg somebody has chosen in place of ours.
     *
     * @param  array{egg?: bool, backup?: bool, older?: bool, fresh?: bool, agree?: bool, world?: 'along'|'fresh'|null, bring?: bool, quiet?: bool, guard?: bool, clean?: list<string>, image?: string|null}  $wish  world: what another extension wants for
     *                                                                                                        it (Versions::begin); fresh: the box on our page;
     *                                                                                                        agree: the yes to Mojang's licence, which only a person can give
     */
    public function change(Server $server, User $user, string $id, string $version, string $build, array $wish): Change
    {
        $this->offered($server, $id, $version);
        $software = Software::find($id);
        $found = $this->plan->change($server, $user, $software, $version, $build, $wish['egg'] ?? true, $wish['world'] ?? null);
        $to = $found['to'] + [
            'egg_id' => ($found['egg']['move'] ?? false) ? $found['egg']['id'] : null,
            'image' => $found['java']['image'] ?? null,
            'variables' => $found['variables'],
        ];
        throw_if($software->way === 'zip' && ! ($wish['agree'] ?? false), Refused::class, 'agree');
        $steps = match ($software->way) {
            'jar' => ['fetch', 'check', 'stop', 'backup', 'swap', 'start', 'watch'],
            'zip' => ['fetch', 'check', 'unpack', 'stop', 'backup', 'swap', 'start', 'watch'],
            default => ['stop', 'backup', 'swap', 'install', 'start', 'watch'],
        };

        // A new world only when asked for. Where the old one cannot come along whole, it stays as it is otherwise.
        $world = ($wish['fresh'] ?? false) && $found['world_name'] !== null ? 'fresh' : ($found['world'] === 'apart' ? null : $found['world']);
        if ($world === 'fresh') {
            $found['worlds'] = 'fine';
            $found['stops'] = array_values(array_diff($found['stops'], ['space']));
        }
        $data = ['jar' => $software->way === 'jar'] + ($software->way === 'zip' ? ['zip' => true] : []);
        if ($found['running'] && ($wish['guard'] ?? false)) {
            $data['guard'] = true;
        }
        if (($wish['image'] ?? null) !== null && $wish['image'] !== $server->image) {
            $to['image'] = $this->image($server, $user, $to['egg_id'], $wish['image']);
            $found['stops'] = array_values(array_diff($found['stops'], ['java']));
        }
        // To the other Minecraft: nothing of the one before may lie in the way of the new one, and all of it comes back with the way back.
        $clean = $found['other'] ? [...Aside::KINDS, 'shared'] : ($software->kind === 'bedrock' ? [] : array_values(array_intersect(Aside::KINDS, $wish['clean'] ?? [])));
        // Asked for now, because nobody can be asked while the change runs. What cannot come along is told there.
        if (! in_array('addons', $clean, true) && (($wish['bring'] ?? false) || ($wish['quiet'] ?? false))) {
            throw_if(Shop::there() !== 'yes', Refused::class, 'along');
            $ready = \Market\Ahead::prepare($server, $user, $id, $version, $wish['bring'] ?? false, $wish['quiet'] ?? false);
            if ($ready['steps'] !== []) {
                $data['along'] = ['ready' => $ready, 'names' => $ready['names'], 'off' => $ready['off'], 'left' => $ready['left']];
                array_splice($steps, array_search('start', $steps, true), 0, 'along');
            }
        }
        if ($world !== null) {
            $data['world'] = ['action' => $world, 'name' => $found['world_name']] + ($world === 'fresh' ? [] : $found['extras']);
            array_splice($steps, array_search('swap', $steps, true), 0, 'world');
        }
        if ($clean !== []) {
            $data['clean'] = $clean;
            array_splice($steps, array_search('swap', $steps, true), 0, 'aside');
        }

        return $this->begin($server, $user, 'change', $found, $to, $steps, $data, $wish);
    }

    /** Only an image of the egg, as on the panel's own page, and only with the right for it. */
    private function image(Server $server, User $user, ?int $egg, string $image): string
    {
        abort_unless($user->can('startup.docker-image', $server), 403);
        $egg = $egg === null ? $server->egg : Egg::query()->findOrFail($egg);
        throw_unless(in_array($image, array_values((array) $egg->docker_images), true), Refused::class, 'image');

        return $image;
    }

    /** @param array{backup?: bool, older?: bool, world?: 'fresh'|null} $wish */
    public function back(Server $server, User $user, Change $last, array $wish): Change
    {
        $found = $this->plan->back($server, $user, $last, $wish['world'] ?? null);
        $files = new ServerFiles($server);
        throw_if($files->in('/'.$last->folder().'/old') === [], Refused::class, 'nothing');

        $steps = ['stop', 'backup', 'swap', 'start', 'watch'];
        $data = ['of' => $last->id] + (($last->data['zip'] ?? false) ? ['zip' => true] : []);
        if (in_array($found['world'], ['restore', 'carry', 'keep', 'fresh'], true)) {
            $data['world'] = $found['world'] === 'restore' ? ['action' => 'restore', 'folders' => $found['folders']] : ['action' => $found['world'], 'name' => $found['world_name']] + ($found['world'] === 'fresh' ? [] : $found['extras']);
            array_splice($steps, 2, 0, 'world');
        }
        if (($last->data['away'] ?? []) !== []) {
            $data['away_of'] = $last->data['away'];
            array_splice($steps, array_search('start', $steps, true), 0, 'asideback');
        }
        if (isset($last->data['along']['id']) && Shop::there() === 'yes' && \Market\Ahead::undoable($server, $last->data['along']['id'])) {
            $data['along_of'] = $last->data['along']['id'];
            array_splice($steps, array_search('start', $steps, true), 0, 'alongback');
        }

        return $this->begin($server, $user, 'back', $found, $last->from, $steps, $data, $wish);
    }

    /**
     * @param  array<string, mixed>  $plan
     * @param  array<string, mixed>  $to
     * @param  list<string>  $steps
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $wish
     */
    private function begin(Server $server, User $user, string $kind, array $plan, array $to, array $steps, array $data, array $wish): Change
    {
        throw_if($plan['stops'] !== [], Refused::class, $plan['stops'][0] ?? '');
        abort_if($plan['rights'] !== [], 403);
        throw_if($plan['worlds'] === 'older' && ! ($wish['older'] ?? false), Refused::class, 'older');
        throw_if(($wish['backup'] ?? false) && ! $plan['backup']['possible'], Refused::class, 'backup');

        $without = array_filter(['backup' => ! ($wish['backup'] ?? false), 'start' => ! $plan['running'], 'watch' => ! $plan['running']]);
        $change = DB::transaction(function () use ($user, $server, $kind, $plan, $to, $steps, $data, $without): Change {
            // Two people pressing at the same time: the second one sees the change of the first.
            Server::query()->whereKey($server->id)->lockForUpdate()->first();
            throw_if(Change::runningOn($server) !== null, Refused::class, 'busy');

            return Change::query()->create([
                'server_id' => $server->id, 'user_id' => $user->id, 'user_name' => $user->username,
                'kind' => $kind, 'status' => 'running',
                'steps' => $steps = array_values(array_diff($steps, array_keys($without))), 'step' => $steps[0],
                'from' => $plan['now'] + [
                    'sha' => $plan['sha'], 'program' => $plan['program'], 'egg_id' => $server->egg_id, 'image' => $server->image, 'startup' => $server->startup,
                    'variables' => ServerVariable::query()->where('server_id', $server->id)->with('variable')->get()
                        ->filter(fn (ServerVariable $v): bool => $v->variable !== null)
                        ->mapWithKeys(fn (ServerVariable $v): array => [$v->variable->env_variable => (string) $v->variable_value])->all(),
                ],
                'to' => array_filter($to, fn (mixed $x): bool => $x !== null),
                'data' => $data + ['was_running' => $plan['running'], 'needs' => $plan['needs']],
            ]);
        });
        Work::next($change, 0);

        return $change;
    }
}
