<?php

declare(strict_types=1);

namespace Versions;

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Pterodactyl\Contracts\Backups\InitiatesBackups;
use Pterodactyl\Contracts\Servers\ChangesServerEgg;
use Pterodactyl\Contracts\Servers\ReinstallsServers;
use Pterodactyl\Contracts\Servers\SendsServerPower;
use Pterodactyl\Contracts\Servers\UpdatesServerDockerImage;
use Pterodactyl\Contracts\Servers\UpdatesServerVariable;
use Pterodactyl\Exceptions\Http\Connection\DaemonConnectionException;
use Pterodactyl\Facades\Activity;
use Pterodactyl\Facades\Daemon;
use Pterodactyl\Models\Backup;
use Pterodactyl\Models\Egg;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\ServerVariable;
use RuntimeException;
use Throwable;

/**
 * The work of a change, step by step. Every step can run again without harm: it looks at what is there and does only what is missing.
 * The new file is fetched and checked while the server still runs, so that it stands still only for the backup and the swap.
 */
final class Steps
{
    /** What belongs to the software besides its jar. Kept with it, so that the way back is complete. */
    private const array PARTS = [Running::ARGUMENTS, 'libraries/net/minecraftforge', 'libraries/net/neoforged', 'quilt-server-launcher.properties'];

    /** The installer of Quilt moves its own libraries here and stops when a folder of that name is there already, as every Paper has one. */
    private const string LIBRARIES = 'libraries';

    private const int NEXT = 0;

    private const int WAIT = 3;

    /** Seconds until a server that does not stop, a download that stands still or a start without an end is given up. */
    private const int STOP = 180;

    private const int STALL = 90;

    private const int START = 300;

    private const int INSTALL = 3600;

    private const int BACKUP = 4 * 3600;

    /** How often putting everything back is tried: about ten minutes, long enough for a node that starts anew. */
    private const int UNDO = 20;

    private Server $server;

    private ServerFiles $files;

    public function __construct(
        private readonly Sources $sources,
        private readonly Eggs $eggs,
        private readonly SendsServerPower $power,
        private readonly ReinstallsServers $reinstall,
        private readonly ChangesServerEgg $changeEgg,
        private readonly UpdatesServerDockerImage $changeImage,
        private readonly UpdatesServerVariable $changeVariable,
        private readonly InitiatesBackups $backups,
    ) {}

    /** @return int seconds to wait before the next step */
    public function run(Change $change): int
    {
        $server = $change->server();
        if ($server === null) {
            return self::NEXT;
        }
        $this->server = $server;
        $this->files = new ServerFiles($server);
        // What is written down on the way belongs to the person who asked for it.
        if (($user = $change->user()) !== null) {
            Auth::setUser($user);
        }
        try {
            if (isset($change->data['undo'])) {
                return $this->undo($change, ...$change->data['undo']);
            }
            // Asked for during the last step before the swap: it still counts, because nothing is swapped yet.
            if ($change->cancel && ($change->cancellable() || ($change->step === 'swap' && ! ($change->data['swapping'] ?? false)))) {
                return $this->undo($change, 'cancelled', 'cancelled');
            }
            throw_if($server->isSuspended() || $server->transfer !== null, Refused::class, 'busy');
            // Rights can be taken away while a change runs. Until the files are swapped it then ends; after that it is brought to an end,
            // because half a change is worse for the server than a whole one.
            throw_unless(($change->data['swapping'] ?? false) || $change->allowed($server), Refused::class, 'rights');

            return $this->{$change->step}($change);
        } catch (Overtaken $problem) {
            throw $problem;
        } catch (Refused $problem) {
            return $this->undo($change, 'failed', $problem->getMessage());
        } catch (Throwable $problem) {
            // The node or a source may be away for a moment.
            $again = ($change->data['again'] ?? 0) + 1;
            if ($again <= 5) {
                $this->remember($change, ['again' => $again]);

                return self::WAIT * $again;
            }
            report($problem);

            return $this->undo($change, 'failed', $change->step);
        } finally {
            Auth::forgetGuards();
        }
    }

    private function fetch(Change $change): int
    {
        $want = $change->to;
        $new = $change->folder().'/new.jar';
        if (! isset($change->data['size'])) {
            $file = $this->sources->file($want['software'], $want['version'], $want['build']);
            $this->files->folder('.versions');
            $this->files->folder($change->folder());
            if ($change->data['zip'] ?? false) {
                return $this->bring($change, $file);
            }
            if ($file['push']) {
                $body = $this->sources->starter($want['version'], $want['build']);
                $this->files->write($new, $body);
                $this->remember($change, ['size' => strlen($body), 'algo' => 'sha256', 'hash' => hash('sha256', $body)]);

                return $this->forward($change);
            }
            $found = $this->sources->locate($file['url'], Software::isOwn($want['software']));
            throw_if($file['size'] !== null && $file['size'] !== $found['size'], RuntimeException::class, 'The file has another size than announced.');
            $this->remember($change, ['size' => $found['size'], 'algo' => $file['algo'], 'hash' => $file['hash'], 'got' => 0, 'moved' => time()]);
            try {
                $this->remember($change, ['pull' => $this->files->pull($found['url'], $change->folder(), 'new.jar')]);
            } catch (DaemonConnectionException $problem) {
                // The owner of the node can switch off downloads (api.disable_remote_download).
                throw str_contains($problem->getMessage(), 'not currently enabled') ? new Refused('pull') : $problem;
            }

            return self::WAIT;
        }
        $got = $this->files->in('/'.$change->folder())['new.jar']['size'] ?? 0;
        $size = $change->data['size'];
        if ($got >= $size) {
            return $this->forward($change);
        }
        if ($got > ($change->data['got'] ?? 0)) {
            $this->remember($change, ['got' => $got, 'moved' => time()]);
        } elseif (time() - ($change->data['moved'] ?? 0) > self::STALL) {
            throw new Refused('fetch');
        }
        $change->percent = max($change->percent, min(40, (int) (40 * $got / $size)));

        return self::WAIT;
    }

    /** The file is read back from the node: what counts is what really lies there. */
    private function check(Change $change): int
    {
        $data = $change->data;
        if ($data['zip'] ?? false) {
            // Looked at before it was handed on. Now only: did all of it arrive?
            throw_if(($this->files->in('/'.$change->folder().'/new')[Release::ARCHIVE]['size'] ?? 0) !== $data['size'], Refused::class, 'fetch');

            return $this->forward($change);
        }
        $found = $this->files->borrow($change->folder().'/new.jar', fn (string $path): array => Running::read($path) + ['hash' => hash_file($data['algo'] ?? 'sha256', $path), 'config' => Listen::bundled($path)]);
        // Pufferfish publishes no sum: then only its size and what it says about itself can be looked at, and the summary has said so.
        if (($data['hash'] ?? null) !== null && ! hash_equals($data['hash'], $found['hash'])) {
            throw new Refused('check');
        }
        // And it has to be what was asked for, whatever its hash is.
        $want = $change->to;
        $same = $found['software'] === $want['software'] || ($found['software'] === 'paper' && in_array($want['software'], ['purpur', 'folia', 'pufferfish', 'leaves'], true))
            // These say nothing or something else about themselves. What counts is the sum: from their makers, or from the owner of the panel.
            || (($data['hash'] ?? null) !== null && ($want['software'] === 'pocketmine' || Software::isOwn($want['software'])));
        // Waterfall is numbered by what it lets in, and snapshots of Mojang call themselves by other names.
        $version = $found['version'] === null || in_array($want['software'], ['vanilla', 'waterfall'], true) || Software::isOwn($want['software']) || $found['version'] === $want['version'];
        if (! $same || ! $version) {
            throw new Refused('check');
        }
        $change->to = ['sha' => $found['sha']] + $want;
        $this->remember($change, ['config' => $found['config']]);

        return $this->forward($change);
    }

    /**
     * Mojang's site does not answer the node's own downloads, so the file comes by way of the panel. Here it is checked too: its sum is the one
     * Mojang's storage gives for this address, and then it is looked at from outside: what it holds, and that nothing in it leads elsewhere.
     */
    private function bring(Change $change, array $file): int
    {
        $folder = $change->folder().'/new';
        $this->files->folder($folder);
        // One that a killed worker has left of this change goes first, and the new one is written down before it is filled.
        Scratch::drop($change->data['here'] ?? null);
        $this->remember($change, ['here' => $here = Scratch::make()]);
        $change->save();
        try {
            try {
                Outside::save($file['url'], $here, $file['size'], 600);
                throw_unless(hash_equals($file['hash'], (string) hash_file($file['algo'], $here)), Refused::class, 'check');
            } catch (Throwable $problem) {
                $this->sources->forget($change->to['version']);
                throw $problem;
            }
            $found = Bedrock::inspect($here);
            $this->files->send($here, "$folder/".Release::ARCHIVE);
        } finally {
            @unlink($here);
        }
        $this->remember($change, ['here' => null, 'size' => $file['size'], 'brought' => $found['units'], 'program' => $found['program'], 'address' => $found['address']]);

        return $this->forward($change);
    }

    /** While the server still runs. The node answers when it is done. */
    private function unpack(Change $change): int
    {
        $folder = $change->folder().'/new';
        if ($this->files->has("$folder/".Release::ARCHIVE)) {
            $this->files->decompress(Release::ARCHIVE, "/$folder");
            throw_if(($this->files->in("/$folder")[Bedrock::PROGRAM]['size'] ?? 0) !== $change->data['program'], Refused::class, 'check');
            $this->files->runnable("$folder/".Bedrock::PROGRAM);
            $this->files->remove("$folder/".Release::ARCHIVE);
        }

        return $this->forward($change);
    }

    private function stop(Change $change): int
    {
        $state = $this->state();
        if ($state === 'offline') {
            return $this->forward($change);
        }
        // Nobody is thrown out by force here: that can damage a world.
        throw_unless($this->halt($change, $state), Refused::class, 'stop');

        return self::WAIT;
    }

    /** Tells a running server to stop. False: it does not listen. */
    private function halt(Change $change, string $state): bool
    {
        if (! isset($change->data['stopping'])) {
            $this->power->send($this->server, 'stop');
            $this->remember($change, ['stopping' => time(), 'halted' => true, 'asked' => time(), 'loading' => $state === 'starting']);
        } elseif (time() - $change->data['stopping'] > self::STOP) {
            return false;
        } elseif (($change->data['loading'] ?? false) && time() - ($change->data['asked'] ?? 0) > 30) {
            // A game that is still loading answers "stop" with an error and goes on: it is told again until it hears.
            $this->power->send($this->server, 'stop');
            $this->remember($change, ['asked' => time()]);
        }

        return true;
    }

    /** Somebody has started it again: it is told to stop once more, and the second time the change ends. */
    private function stopAgain(Change $change): int
    {
        isset($change->data['shifted']) && $this->remember($change, ['played' => true]);
        throw_if(($change->data['restarted'] ?? 0) > 0, Refused::class, 'started');
        $this->remember($change, ['restarted' => 1, 'stopping' => null]);
        $change->step = 'stop';

        return self::NEXT;
    }

    private function backup(Change $change): int
    {
        if (! isset($change->data['backup'])) {
            $name = $this->server->name.': '.trim(($change->from['name'] ?? '').' '.($change->from['version'] ?? ''));
            try {
                $backup = $this->backups->initiate($this->server, mb_strimwidth($name, 0, 190));
            } catch (Throwable $problem) {
                report($problem);
                throw new Refused('backup');
            }
            $this->remember($change, ['backup' => $backup->uuid, 'backup_name' => $backup->name, 'since' => time()]);

            return self::WAIT;
        }
        $backup = Backup::query()->where('uuid', $change->data['backup'])->first();
        if ($backup?->completed_at !== null && $backup->is_successful) {
            return $this->forward($change);
        }
        if ($backup === null || $backup->completed_at !== null || time() - $change->data['since'] > self::BACKUP) {
            throw new Refused('backup');
        }

        return self::WAIT * 2;
    }

    private function swap(Change $change): int
    {
        // Somebody may have started it again during a long backup.
        if ($this->state() !== 'offline') {
            return $this->stopAgain($change);
        }
        $folder = $change->folder();
        if (! isset($change->data['swapping'])) {
            $this->remember($change, ['swapping' => true]);
            $change->save();
        }
        $this->files->folder('.versions');
        $this->files->folder($folder);
        $this->files->folder("$folder/old");

        $this->settings($change);
        if ($change->data['zip'] ?? false) {
            return $this->exchange($change);
        }
        $jar = $this->eggs->jar($this->server->startup, $this->server->egg, $this->server);

        // First everything of the old software goes away, then the new comes in.
        $kept = $this->files->in("/$folder/old");
        $source = $change->kind === 'back' ? '.versions/'.$change->data['of'].'/old' : null;
        if (! ($change->data['cleared'] ?? false)) {
            if (! isset($change->data['whole'])) {
                $this->remember($change, ['whole' => $source === null ? ($change->to['software'] ?? null) === 'quilt' : $this->files->has("$source/".self::LIBRARIES)]);
                $change->save();
            }
            foreach (array_unique(array_filter([$change->from['jar'], $jar, ...self::parts($change)])) as $part) {
                $name = str_replace('/', '__', $part);
                if (! isset($kept[$name]) && $this->files->has($part)) {
                    $this->files->move($part, "$folder/old/$name");
                }
            }
            $this->remember($change, ['cleared' => true]);
            $change->save();
        }
        if ($source !== null) {
            foreach (array_keys($this->files->in('/'.$source)) as $name) {
                $this->files->move("$source/$name", self::place((string) $name));
            }
            throw_if($this->files->in('/'.$source) !== [], Refused::class, 'swap');
        } elseif ($change->data['jar'] ?? true) {
            throw_if($jar === null, Refused::class, 'swap');
            if (isset($this->files->in('/'.$folder)['new.jar'])) {
                $this->files->move("$folder/new.jar", $jar);
            }
            throw_unless($this->files->has($jar), Refused::class, 'swap');
        }
        $this->listen($change);
        if ($change->kind === 'back') {
            $this->unlisten(Change::query()->find($change->data['of'])?->data['listened'] ?? null);
        }

        return $this->forward($change);
    }

    /** The same with a whole release. Worlds, settings, lists and what people have added themselves are not among what is moved. */
    private function exchange(Change $change): int
    {
        $before = $change->kind === 'back' ? Change::query()->findOrFail($change->data['of']) : null;
        if (! isset($change->data['units'])) {
            $this->remember($change, $before !== null
                ? ['units' => $before->data['units'], 'program' => $before->from['program'] ?? null]
                : ['units' => Release::units($this->files, $change->data['brought'], $this->broughtBefore($change))]);
            $change->save();
        }
        $release = $this->exchanged($change);
        if (! ($change->data['cleared'] ?? false)) {
            $release->putAside();
            $this->remember($change, ['cleared' => true]);
            $change->save();
        }
        $release->bringIn();
        throw_if($before === null && ($this->files->in('/')[Bedrock::PROGRAM]['size'] ?? 0) !== $change->data['program'], Refused::class, 'swap');
        if ($before !== null) {
            $this->unlisten($before->data['listened'] ?? null);

            return $this->forward($change);
        }
        $old = $change->folder().'/old/'.Bedrock::MODULES;
        if ($this->files->has(Bedrock::MODULES) && $this->files->has($old)) {
            $modules = Bedrock::modules($this->files->text(Bedrock::MODULES), $this->files->text($old));
            $modules === null || $this->files->write(Bedrock::MODULES, $modules);
        }
        if ($change->data['address'] ?? false) {
            $this->address($change);
        }
        if ($this->files->has($change->folder().'/new')) {
            $this->files->remove($change->folder().'/new');
        }

        return $this->forward($change);
    }

    private function exchanged(Change $change): Release
    {
        return new Release($this->files, $change->data['units'], $change->folder().'/old', $change->kind === 'back' ? ".versions/{$change->data['of']}/old" : $change->folder().'/new');
    }

    /** What the release that lies here now had brought, if we put it there. @return list<string> */
    private function broughtBefore(Change $change): array
    {
        $last = Change::query()->where('server_id', $change->server_id)->where('status', 'done')->whereKeyNot($change->id)->latest('id')->first();

        return $last !== null && $last->kind === 'change' && isset($change->from['program']) && ($last->data['program'] ?? null) === $change->from['program'] ? $last->data['brought'] ?? [] : [];
    }

    /** Newer releases tell every player the address to connect to, and inside a container they only know one that nobody else can reach. */
    private function address(Change $change): void
    {
        $place = $this->server->allocation;
        $address = Bedrock::reachable($place?->ip_alias, $place?->ip);
        $old = $this->files->text('server.properties');
        [$new, $known] = Bedrock::address($old, $address);
        if ($new !== null) {
            // Written down first: a worker that dies in between would not find what to take back.
            $this->remember($change, ['listened' => ['file' => 'server.properties', 'lines' => Listen::changed($old, $new)]]);
            $change->save();
            $this->files->write('server.properties', $new);
        }
        if (! $known) {
            $this->remember($change, ['unknown_address' => true]);
        }
    }

    /** Another proxy than before listens on the server's main port. */
    private function listen(Change $change): void
    {
        $software = $change->to['software'] ?? '';
        $file = Listen::FILES[$software] ?? null;
        $port = $this->server->allocation?->port;
        if ($file === null || $port === null || $software === ($change->from['software'] ?? null)) {
            return;
        }
        $old = $this->files->has($file) ? $this->files->text($file) : null;
        $new = Listen::on($software, $old, $change->data['config'] ?? null, $port);
        if ($new !== null && $new !== $old) {
            $this->files->write($file, $new);
            if ($old !== null) {
                $this->remember($change, ['listened' => ['file' => $file, 'lines' => Listen::changed($old, $new)]]);
            }
        }
    }

    /** @return list<string> */
    private static function parts(Change $change): array
    {
        $whole = $change->data['whole'] ?? false;

        return $whole ? [self::LIBRARIES, ...array_values(array_filter(self::PARTS, fn (string $part): bool => ! str_starts_with($part, self::LIBRARIES.'/')))] : self::PARTS;
    }

    /** Folders are kept under a flat name: libraries__net__neoforged. */
    private static function place(string $kept): string
    {
        foreach (self::PARTS as $part) {
            if (str_replace('/', '__', $part) === $kept) {
                return $part;
            }
        }

        return $kept;
    }

    /** Egg, image, start command and variables. */
    private function settings(Change $change): void
    {
        $to = $change->to;
        $server = $this->server;
        if ($change->kind === 'back') {
            self::settle($server, $to, $this->changeEgg);
            $this->server = Server::query()->findOrFail($server->id);

            return;
        }
        if (isset($to['egg_id']) && $to['egg_id'] !== $server->egg_id) {
            $server = $this->changeEgg->change($server, Egg::query()->findOrFail($to['egg_id']), true);
            Activity::event('server:versions.egg')->subject($server)->property(['egg' => $server->egg->name])->log();
        }
        if (isset($to['image']) && $to['image'] !== $server->image) {
            $server = $this->changeImage->update($server, $to['image']);
        }
        foreach ($server->egg->variables as $variable) {
            $value = $to['variables'][$variable->env_variable] ?? null;
            if ($value !== null && $server->resolvedVariables()->firstWhere('id', $variable->id)?->server_value !== $value) {
                $this->changeVariable->update($server, $variable->id, $value);
            }
        }
        $this->server = Server::query()->findOrFail($server->id);
    }

    /** Runs the install script of the egg in the container the node makes for it. The panel never runs an installer. */
    private function install(Change $change): int
    {
        if (! isset($change->data['installing'])) {
            $this->beginInstalling();
            $this->remember($change, ['installing' => time()]);
            $change->save();

            return self::WAIT * 2;
        }
        if ($this->server->status === Server::STATUS_INSTALLING) {
            throw_if(time() - $change->data['installing'] > self::INSTALL, Refused::class, 'install');

            return self::WAIT * 2;
        }
        throw_if($this->server->status !== null, Refused::class, 'install');
        // The node calls it a success whatever the script says at its end. What counts is that there is something to start.
        $root = $this->files->in('/');
        $jar = $this->eggs->jar($this->server->startup, $this->server->egg, $this->server);
        throw_unless(($jar !== null && ($root[$jar]['size'] ?? 0) > 0) || isset($root[Running::ARGUMENTS]) || Running::loader($this->files) !== null, Refused::class, 'install');

        return $this->forward($change);
    }

    /** Whoever suspends the server at this very moment is not written over: the row is held from the look until the panel's own writing is done. */
    private function beginInstalling(): void
    {
        $this->server = DB::transaction(function (): Server {
            $server = Server::query()->lockForUpdate()->findOrFail($this->server->id);
            throw_if($server->isSuspended() || $server->transfer !== null, Refused::class, 'busy');

            return $this->reinstall->reinstall($server);
        });
    }

    private function start(Change $change): int
    {
        $software = Software::find($change->to['software'] ?? null);
        if ($software?->eula && ! $this->eulaAccepted()) {
            // The yes to Mojang's licence belongs to the person. The panel asks for it in the console.
            return $this->finish($change, 'eula');
        }
        if ($software?->kind === 'nukkit' && ! $this->files->has('pnx.yml') && ! $this->files->has('nukkit.yml')) {
            // On its first start it asks in the console for a language and for a yes to its licence. Both are for a person.
            return $this->finish($change, 'wizard');
        }
        if ($this->state() === 'offline') {
            if (($change->data['guard'] ?? false) && ! isset($change->data['mark'])) {
                $this->remember($change, ['mark' => Since::mark($this->server, $this->list(...)) + ['world' => $this->eve($change)]]);
            }
            $this->remember($change, ['crashes' => count($this->files->in('/crash-reports'))]);
            $this->power->send($this->server, 'start');
            isset($change->data['mark']) && $this->remember($change, ['begun' => Since::begun()]);
        }
        $this->remember($change, ['starting' => time()]);

        return $this->forward($change);
    }

    /** Whether it really comes up. If not, it is taken back when that was asked for and nobody has touched anything since. */
    private function watch(Change $change): int
    {
        $state = $this->state();
        $since = time() - $change->data['starting'];
        if ($state === 'running') {
            return $this->finish($change, null);
        }
        // Forge writes down why it gave up and may then hang for ever.
        if ($state !== 'offline' && ! isset($change->data['fell']) && $since > 10 && count($this->files->in('/crash-reports')) > ($change->data['crashes'] ?? PHP_INT_MAX)) {
            $this->remember($change, ['fell' => time()]);
        }
        $hangs = $state !== 'offline' && isset($change->data['fell']) && time() - $change->data['fell'] > 60;
        if ($hangs || ($state === 'offline' && ($since > 45 || ($change->data['seen'] ?? false)))) {
            return $this->fell($change);
        }
        if ($state !== 'offline') {
            $this->remember($change, ['seen' => true]);
        }

        return $since > self::START ? $this->finish($change, 'slow') : self::WAIT;
    }

    /** It did not get through its start. */
    private function fell(Change $change): int
    {
        if (! isset($change->data['said'])) {
            $lines = rescue(fn (): array => Daemon::server($this->server)->logs(100), [], false);
            $this->remember($change, ['said' => Since::said($lines), 'up' => Since::wasUp($lines), 'down' => time()]);
        }
        if (! ($change->data['guard'] ?? false)) {
            return $this->finish($change, 'crashed');
        }
        // Until the node has told what people did in the console and over SFTP nobody knows whether somebody has. Meanwhile it may be up again.
        if (time() - $change->data['down'] < Since::TELLS) {
            return self::WAIT;
        }
        $why = match (true) {
            ! isset($change->data['mark'], $change->data['begun']) => 'person',
            $change->data['up'] => 'up',
            default => Since::touched($this->server, $this->list(...), $change->data['mark'], $change->data['begun']) ?? ($this->worldGrew($change) ? 'world' : null),
        };
        if ($why !== null) {
            $this->remember($change, ['stays' => $why]);

            return $this->finish($change, 'crashed');
        }
        // It runs on in a loop or hangs: it is ended by undo(), and then the old one is started, because it ran before.
        $this->remember($change, ['halted' => true, 'unread' => ! isset($change->data['shifted'])]);

        return $this->undo($change, 'failed', 'crashed');
    }

    /** @return array<string, array{size: int, changed: string}> */
    private function list(string $folder): array
    {
        return $this->files->in("/$folder");
    }

    /**
     * How the world lies there before the new software opens it. Its small description is copied, because every version writes its own number into
     * it at once. Null: it does not matter, because the version of the game stays, or the world is a copy already.
     *
     * @return array{name: string|null, parts: array<string, string>}|null
     */
    private function eve(Change $change): ?array
    {
        $software = Software::find($change->to['software'] ?? null);
        if (isset($change->data['shifted']) || $software?->kind === 'proxy' || ($change->from['version'] ?? null) === ($change->to['version'] ?? null)) {
            return null;
        }
        $name = $software?->kind === 'bedrock' ? Bedrock::world($this->files) : World::name($this->files);
        if ($name === null || ! $this->files->has("$name/level.dat")) {
            return ['name' => $name !== null && $this->files->has($name) ? $name : null, 'parts' => []];
        }
        $this->files->folder('.versions');
        $this->files->folder($change->folder());
        $this->files->copy("$name/level.dat", $change->folder().'/level.dat');

        return ['name' => $name, 'parts' => $this->grains($name)];
    }

    /** What a world consists of besides its description, in a few letters for each folder. @return array<string, string> */
    private function grains(string $name): array
    {
        $found = [];
        foreach (World::parts($name) as $folder) {
            $all = array_map(fn (array $one): array => [$one['size'], $one['changed']], $this->files->in("/$folder"));
            ksort($all);
            $all === [] || $found[$folder] = hash('xxh3', (string) json_encode($all));
        }

        return $found;
    }

    /** Has the new version written into the land or the players? The old one may not be able to read that. */
    private function worldGrew(Change $change): bool
    {
        $before = $change->data['mark']['world'] ?? null;
        if ($before === null) {
            return false;
        }
        if ($before['name'] === null) {
            // There was none. One that is there now was made by the new version.
            $name = World::name($this->files);

            return $name !== null && $this->files->has("$name/level.dat");
        }

        return $before['parts'] !== $this->grains($before['name']);
    }

    /** The description of the world as it was before the new version opened it. */
    private function levelBack(Change $change): void
    {
        $name = $change->data['mark']['world']['name'] ?? null;
        if (($change->data['unread'] ?? false) && $name !== null && $this->files->has($change->folder().'/level.dat')) {
            $this->files->copy($change->folder().'/level.dat', "$name/level.dat");
        }
    }

    /** The plugins and mods that were made ready for the new version before anything began: Market puts them there, as a change of its own. */
    private function along(Change $change): int
    {
        $along = $change->data['along'];
        if (Shop::there() !== 'yes') {
            throw new Refused('along');
        }
        if (! isset($along['id'])) {
            $user = $change->user() ?? throw new Refused('rights');
            $along['id'] = \Market\Ahead::begin($this->server, $user, $along['ready'], "versions:$change->id");
            unset($along['ready']);
            $this->remember($change, ['along' => $along]);

            return self::WAIT;
        }
        $now = \Market\Ahead::follow($this->server, $along['id']);
        if ($now['status'] === 'running') {
            $change->percent = max($change->percent, 76 + (int) ($now['percent'] * 0.12));

            return self::WAIT;
        }
        if ($now['status'] !== 'done') {
            $this->remember($change, ['said' => array_filter([$now['why']])]);
            throw new Refused('along');
        }

        return $this->forward($change);
    }

    /** True when Market has put the plugins and mods back, or cannot any more. */
    private function alongUndone(Change $change, int $id): bool
    {
        if (Shop::there() !== 'yes' || ($change->data['along_left'] ?? false)) {
            return true;
        }
        $asked = isset($change->data['along_asked']);
        if (! $asked) {
            $went = rescue(fn (): bool => \Market\Ahead::undo($this->server, $id), false);
            $this->remember($change, $went ? ['along_asked' => time()] : ['along_left' => true]);

            return ! $went;
        }
        $now = \Market\Ahead::follow($this->server, $id);
        if ($now['status'] === 'running' && time() - $change->data['along_asked'] < 900) {
            return false;
        }
        $now['status'] === 'undone' || $this->remember($change, ['along_left' => true]);

        return true;
    }

    /** Going back takes along what came along. */
    private function alongback(Change $change): int
    {
        return $this->alongUndone($change, $change->data['along_of']) ? $this->forward($change) : self::WAIT;
    }

    /** What the person wanted out of the way goes into one folder, with nothing deleted. */
    private function aside(Change $change): int
    {
        throw_if($this->state() !== 'offline', Refused::class, 'started');
        $to = "files_before_{$change->id}";
        if (! isset($change->data['away'])) {
            $all = Aside::list($this->files, $change->data['clean'], $change->from['jar'] ?? null);
            $this->remember($change, ['away' => $all]);

            return self::NEXT;
        }
        if ($change->data['away'] !== []) {
            $this->files->has($to) || $this->files->folder($to);
            $there = $this->files->in("/$to");
            $moves = array_map(fn (string $name): array => ['from' => $name, 'to' => "$to/$name"], array_values(array_filter($change->data['away'], fn (string $name): bool => ! isset($there[$name]) && $this->files->has($name))));
            $moves === [] || $this->files->moveAll($moves);
        }

        return $this->forward($change);
    }

    /** The same files back to where they were. What has grown in their place since then is kept beside them. */
    private function asideUndone(string $id, array $away, int $by): void
    {
        $from = "files_before_$id";
        if ($away === [] || ! $this->files->has($from)) {
            return;
        }
        $there = array_filter($away, fn (string $name): bool => isset($this->files->in("/$from")[$name]));
        $root = $this->files->in('/');
        $grown = array_values(array_filter($there, fn (string $name): bool => isset($root[$name])));
        if ($grown !== []) {
            $after = "files_after_$by";
            $this->files->has($after) || $this->files->folder($after);
            $this->files->moveAll(array_map(fn (string $name): array => ['from' => $name, 'to' => "$after/$name"], $grown));
        }
        $there === [] || $this->files->moveAll(array_map(fn (string $name): array => ['from' => "$from/$name", 'to' => $name], array_values($there)));
        $this->files->in("/$from") === [] && $this->files->remove($from);
    }

    private function asideback(Change $change): int
    {
        throw_if($this->state() !== 'offline', Refused::class, 'started');
        $this->asideUndone((string) $change->data['of'], $change->data['away_of'], $change->id);

        return $this->forward($change);
    }

    private function forward(Change $change): int
    {
        $this->remember($change, ['again' => 0]);
        $place = array_search($change->step, $change->steps, true);
        $next = $change->steps[$place + 1] ?? null;
        if ($next === null) {
            return $this->finish($change, null);
        }
        $change->step = $next;
        $change->percent = max($change->percent, ['check' => 42, 'unpack' => 45, 'stop' => 48, 'backup' => 55, 'aside' => 66, 'swap' => 70, 'install' => 75, 'along' => 76, 'asideback' => 80, 'alongback' => 82, 'start' => 90, 'watch' => 94][$next] ?? 0);

        return self::NEXT;
    }

    private function finish(Change $change, ?string $note): int
    {
        $note ??= ($change->data['unknown_address'] ?? false) ? 'address' : null;
        // Without an old file, on a server that had none, there is nothing to go back to.
        $kept = $this->files->in('/'.$change->folder().'/old') !== [] || isset($change->data['shifted']);
        $change->forceFill(['status' => 'done', 'percent' => 100, 'note' => $note, 'kept' => $kept, 'finished_at' => now()]);
        $about = fn (array $x): string => implode(' ', array_unique(array_filter([$x['name'] ?? '?', $x['version'] ?? null, $x['build'] ?? null])));
        Activity::event('server:versions.'.$change->kind)->subject($this->server)->property(['from' => $about($change->from), 'to' => $about($change->to)])->log();
        // One way back is kept. Older files would only fill the disk.
        rescue(function () use ($change): void {
            $this->stuckOnes($change);
            $old = array_filter(array_keys($this->files->in('/.versions')), fn (string|int $name): bool => (string) $name !== (string) $change->id);
            if ($old !== []) {
                $this->files->remove(...array_map(fn (string|int $name): string => ".versions/$name", $old));
            }
        });
        Change::query()->where('server_id', $change->server_id)->whereKeyNot($change->id)->update(['kept' => false]);
        Newer::keep($change->server_id, false);

        return self::NEXT;
    }

    /** From now on this change is only put back, also after a worker was killed at it. */
    public function giveUp(Change $change, string $status, string $note): void
    {
        $this->remember($change, ['undo' => [$status, $note], 'again' => null, 'stopping' => null]);
        $change->save();
    }

    /**
     * Puts everything back as it was and says why. The node may be away while it is asked for that, so it is tried again for some minutes, and
     * every part of it can be done again. The change runs until then: nobody begins another one on a half server.
     *
     * @return int seconds to wait before the next try
     */
    private function undo(Change $change, string $status, string $note): int
    {
        isset($change->data['undo']) || $this->giveUp($change, $status, $note);
        $moved = ($change->data['swapping'] ?? false) || isset($change->data['shifted']) || isset($change->data['away']);
        try {
            if (! ($change->data['restored'] ?? false)) {
                // Never under a running server: it would write on into a world that is not there any more.
                if ($moved && ($state = $this->state()) !== 'offline') {
                    if ($this->halt($change, $state)) {
                        $this->remember($change, ['played' => true]);

                        return self::WAIT;
                    }

                    return $this->ended($change, $status, 'stuck');
                }
                if (isset($change->data['along']['id']) && ! $this->alongUndone($change, $change->data['along']['id'])) {
                    $change->save();

                    return self::WAIT;
                }
                if ($change->data['swapping'] ?? false) {
                    $this->restore($change);
                }
                $this->worldBack($change);
                $this->asideUndone((string) $change->id, $change->data['away'] ?? [], $change->id);
                $this->levelBack($change);
                $this->remember($change, ['restored' => true]);
                $change->save();
            }
            if (($change->data['halted'] ?? false) && ! ($change->data['woken'] ?? false) && ! $this->server->isSuspended() && $this->state() === 'offline') {
                $this->power->send($this->server, 'start');
                $this->remember($change, ['woken' => true]);
                $change->save();
            }
            $this->tidy($change);
        } catch (Overtaken $problem) {
            throw $problem;
        } catch (Throwable $problem) {
            $again = ($change->data['again'] ?? 0) + 1;
            if ($again <= self::UNDO) {
                $this->remember($change, ['again' => $again]);

                return min(60, self::WAIT * $again);
            }
            report($problem);
            // What was moved is still in the folder of this change and under the other name of the world; the page says where.
            $note = $moved && ! ($change->data['restored'] ?? false) ? 'stuck' : $note;
        }

        return $this->ended($change, $status, $note);
    }

    private function ended(Change $change, string $status, string $note): int
    {
        // Not everything is back: that is no quiet end, also when somebody had asked for it.
        $status = $note === 'stuck' ? 'failed' : $status;
        $change->forceFill(['status' => $status, 'note' => $note, 'finished_at' => now()]);
        if ($status === 'failed') {
            Activity::event('server:versions.failed')->subject($this->server)->property(['to' => trim(($change->to['name'] ?? '').' '.($change->to['version'] ?? ''))])->log();
        }

        return self::NEXT;
    }

    /**
     * The world, after the server was stopped and before any file is swapped. The one from before is never written into: it gets
     * another name, and what the new software gets is a copy, or nothing.
     */
    private function world(Change $change): int
    {
        if (isset($change->data['shifted'])) {
            $this->calm($change);
        } elseif ($this->state() !== 'offline') {
            return $this->stopAgain($change);
        }
        $want = $change->data['world'];
        if ($want['action'] === 'restore') {
            foreach ($want['folders'] as $kept => $name) {
                if ($this->files->has($kept)) {
                    $this->shift($change, $name, "{$name}_after_{$change->id}");
                    $this->shift($change, $kept, $name);
                }
            }
        } elseif ($want['action'] === 'fresh') {
            foreach (['', '_nether', '_the_end'] as $part) {
                $this->shift($change, $want['name'].$part, "{$want['name']}{$part}_before_{$change->id}");
            }
        } elseif (! ($change->data['copied'] ?? false)) {
            $this->copy($change, $want['name']);
        }
        if (in_array($want['action'], ['carry', 'keep'], true)) {
            foreach ($want['stale'] ?? [] as $folder) {
                $this->shift($change, $folder, "{$folder}_before_{$change->id}");
            }
            // Each one in a turn of its own: large ones take minutes.
            if ($this->join($change, $want['name'], $want['join'] ?? [])) {
                return self::NEXT;
            }
        }
        if ($want['action'] === 'carry' && $this->files->has("{$want['name']}/".World::INSIDE.'/world_gen_settings.dat')) {
            $this->arrange($want['name']);
        }

        return $this->forward($change);
    }

    /**
     * Copies one dimension that lies beside the world into the copy of the world. The one beside it is only read.
     *
     * @param  list<array{string, string}>  $all
     * @return bool whether there was one to do
     */
    private function join(Change $change, string $name, array $all): bool
    {
        [$folder, $dimension] = array_find($all, fn (array $one): bool => ! in_array($one[0], $change->data['joined'] ?? [], true)) ?? [null, null];
        if ($folder === null) {
            return false;
        }
        if ($this->files->has("$folder/$dimension")) {
            $archive = $this->pack($change, $dimension, $folder);
            $this->remember($change, ['joining' => ["$folder/$archive", "$name/$archive"]]);
            $change->save();
            $this->calm($change);
            if ($this->files->has("$name/$dimension")) {
                $this->files->remove("$name/$dimension");
            }
            $this->files->move("$folder/$archive", "$name/$archive");
            $this->files->decompress($archive, "/$name");
            $this->calm($change);
            throw_unless($this->files->has("$name/$dimension"), Refused::class, 'world');
            $this->files->remove("$name/$archive");
        }
        $this->remember($change, ['joined' => [...$change->data['joined'] ?? [], $folder], 'joining' => null, 'again' => 0]);

        return true;
    }

    private function copy(Change $change, string $name): void
    {
        $kept = "{$name}_before_{$change->id}";
        if (! in_array([$name, $kept], $change->data['shifted'] ?? [], true)) {
            // Somebody's own folder of that name is not ours to replace.
            throw_if($this->files->has($kept), Refused::class, 'world');
            $was = $this->written($name);
            $this->remember($change, ['archive' => $this->pack($change, $name)]);
            // Packing takes minutes. What was packed while somebody played is torn, and a world that is played does not get another name.
            $this->calm($change);
            throw_if($this->written($name) !== $was, Refused::class, 'started');
            $this->shift($change, $name, $kept);
        }
        // Half a copy from a try before. The whole world is under the other name.
        if ($this->files->has($name) && $this->files->has($kept)) {
            throw_if($this->played($change, $name, $kept), Refused::class, 'started');
            $this->files->remove($name);
        }
        $this->files->decompress($change->data['archive']);
        $this->calm($change);
        throw_if($this->played($change, $name, $kept), Refused::class, 'started');
        $this->remember($change, ['copied' => true]);
        $change->save();
        $this->files->remove($change->data['archive']);
    }

    /** Nobody has started the server while its world is in our hands. */
    private function calm(Change $change): void
    {
        if ($this->state() !== 'offline') {
            isset($change->data['shifted']) && $this->remember($change, ['played' => true]);
            throw new Refused('started');
        }
    }

    /** When the game last wrote into a world. 0: it does not say. */
    private function written(string $name): int
    {
        return strtotime($this->files->in("/$name")['level.dat']['changed'] ?? '') ?: 0;
    }

    /** Whether somebody has played in the copy of a world. An unpacked file is as old as the packed one, give or take the second an archive rounds. */
    private function played(Change $change, string $copy, string $kept): bool
    {
        [$new, $old] = [$this->written($copy), $this->written($kept)];
        if ($new !== 0 && $old !== 0 && abs($new - $old) > 2) {
            $this->remember($change, ['played' => true]);
        }

        return $change->data['played'] ?? false;
    }

    /** Packs a folder. A worker that dies while the node packs never learns the name: what is new since then is thrown away before the next try. */
    private function pack(Change $change, string $name, string $in = ''): string
    {
        $this->unpacked($change);
        $this->remember($change, ['packing' => ['in' => $in, 'there' => $this->archives($in)]]);
        $change->save();
        $archive = $this->files->compress($name, "/$in");
        $this->remember($change, ['packing' => null]);

        return $archive;
    }

    private function unpacked(Change $change): void
    {
        $was = $change->data['packing'] ?? null;
        $left = $was === null ? [] : array_diff($this->archives($was['in']), $was['there']);
        if ($left !== []) {
            $this->files->remove(...array_map(fn (string $one): string => ltrim("{$was['in']}/$one", '/'), array_values($left)));
        }
    }

    /** @return list<string> */
    private function archives(string $in): array
    {
        return array_values(array_filter(array_map(strval(...), array_keys($this->files->in("/$in"))), fn (string $name): bool => preg_match('/^archive-.+\.tar\.gz$/', $name) === 1));
    }

    private function arrange(string $name): void
    {
        $this->files->folder("$name/data");
        $this->files->folder("$name/".World::OUTSIDE);
        foreach (World::SHARED as $file) {
            $from = "$name/".World::INSIDE."/$file.dat";
            $to = "$name/".World::OUTSIDE."/$file.dat";
            if ($this->files->has($from)) {
                if ($this->files->has($to)) {
                    $this->files->remove($to);
                }
                $this->files->move($from, $to);
            }
        }
    }

    /** Renames a folder. Written down first, so that it can be taken back wherever the change stops. */
    private function shift(Change $change, string $from, string $to): void
    {
        $moved = $change->data['shifted'] ?? [];
        if (! $this->files->has($from) && ! in_array([$from, $to], $moved, true)) {
            return;
        }
        if (! in_array([$from, $to], $moved, true)) {
            $this->remember($change, ['shifted' => [...$moved, [$from, $to]]]);
            $change->save();
        }
        if ($this->files->has($from) && ! $this->files->has($to)) {
            $this->files->move($from, $to);
        }
    }

    /** Only gives names back, which is quick and can be done again. Nothing is deleted before the whole world is in its place. */
    private function worldBack(Change $change): void
    {
        $want = $change->data['world'] ?? [];
        $restores = ($want['action'] ?? null) === 'restore';
        foreach (array_reverse($change->data['shifted'] ?? []) as [$from, $to]) {
            if (! $this->files->has($to)) {
                continue;
            }
            if (! $restores && $this->files->has($from)) {
                // Our copy goes, because the whole world is still there under the other name. What was played on stays, aside.
                $copy = $want['action'] !== 'fresh' && $from === $want['name'] && ! isset($change->data['starting']) && ! $this->played($change, $from, $to);
                if ($copy) {
                    $this->files->folder('.versions');
                    $this->files->folder($change->folder());
                } else {
                    $this->remember($change, ['aside' => "{$from}_after_{$change->id}"]);
                }
                $this->files->move($from, $copy ? $change->folder().'/copy' : "{$from}_after_{$change->id}");
            }
            if (! $this->files->has($from)) {
                $this->files->move($to, $from);
            }
        }
    }

    /** What a change that was put back has left lying, on the server and here. */
    private function tidy(Change $change): void
    {
        Scratch::drop($change->data['here'] ?? null);
        if (isset($change->data['pull'])) {
            rescue(fn () => $this->files->stopPull($change->data['pull']), report: false);
        }
        $this->unpacked($change);
        $this->unarchive($change);
        $this->clean($change);
        $this->stuckOnes($change);
    }

    private function unarchive(Change $change): void
    {
        foreach ([...$change->data['joining'] ?? [], $change->data['archive'] ?? null] as $archive) {
            if ($archive !== null && $this->files->has($archive)) {
                $this->files->remove($archive);
            }
        }
    }

    /** One that stopped halfway could not take its packed world away, which is as large as the world. The world itself stays under its other name. */
    private function stuckOnes(Change $change): void
    {
        foreach (Change::query()->where('server_id', $change->server_id)->where('note', 'stuck')->whereKeyNot($change->id)->get() as $stuck) {
            if (isset($stuck->data['archive']) || isset($stuck->data['joining'])) {
                $this->unarchive($stuck);
                $this->remember($stuck, ['archive' => null, 'joining' => null]);
                $stuck->save();
            }
        }
    }

    /** The address a change wrote goes back to what it was, wherever it still stands as written. @param array<string, mixed>|null $listened */
    private function unlisten(?array $listened): void
    {
        if ($listened !== null && $this->files->has($listened['file'])) {
            $now = $this->files->text($listened['file']);
            $was = Listen::undone($now, $listened['lines']);
            if ($was !== $now) {
                $this->files->write($listened['file'], $was);
            }
        }
    }

    private function restore(Change $change): void
    {
        $this->unlisten($change->data['listened'] ?? null);
        $folder = $change->folder();
        $server = $this->server;
        // A failed install script would lock the server, though it is whole again after this.
        if (in_array($server->status, [Server::STATUS_REINSTALL_FAILED, Server::STATUS_INSTALL_FAILED], true) && isset($change->data['installing'])) {
            $server->forceFill(['status' => null])->save();
        }
        if ($change->data['zip'] ?? false) {
            if (isset($change->data['units'])) {
                $release = $this->exchanged($change);
                if (($change->data['cleared'] ?? false) && ! ($change->data['emptied'] ?? false)) {
                    $release->takeOut();
                    $this->remember($change, ['emptied' => true]);
                    $change->save();
                }
                $release->putBack();
            }
            self::settle($server, $change->from, $this->changeEgg);

            return;
        }
        $jar = $this->eggs->jar($server->startup, $server->egg, $server);
        $kept = array_map(strval(...), array_keys($this->files->in("/$folder/old")));
        if (! isset($change->data['olds'])) {
            $this->remember($change, ['olds' => $kept]);
            $change->save();
        }
        $cleared = $change->data['cleared'] ?? false;
        foreach (array_unique(array_filter([$jar, $change->from['jar'], ...self::parts($change)])) as $part) {
            $name = str_replace('/', '__', $part);
            if (! in_array($name, $kept, true) && in_array($name, $change->data['olds'], true)) {
                continue; // It is back already, from a try before.
            }
            // Only what the change itself brought goes away: something old that was never moved stays.
            if (($cleared || in_array($name, $kept, true)) && $this->files->has($part)) {
                if ($change->kind === 'back') {
                    $this->files->move($part, ".versions/{$change->data['of']}/old/$name");
                } else {
                    $this->files->remove($part);
                }
            }
            if (in_array($name, $kept, true)) {
                $this->files->move("$folder/old/$name", $part);
            }
        }
        self::settle($server, $change->from, $this->changeEgg);
    }

    /** Egg, start command, image and stored values exactly as they were. @param array<string, mixed> $was */
    private static function settle(Server $server, array $was, ChangesServerEgg $changeEgg): void
    {
        if ($was['egg_id'] !== $server->egg_id && ($egg = Egg::query()->find($was['egg_id'])) !== null) {
            $server = $changeEgg->change($server, $egg);
        }
        $server->forceFill(['startup' => $was['startup'], 'image' => $was['image']])->save();
        foreach ($server->egg->variables as $variable) {
            $value = $was['variables'][$variable->env_variable] ?? null;
            $stored = ServerVariable::query()->where('server_id', $server->id)->where('variable_id', $variable->id);
            $value === null ? $stored->delete() : $stored->updateOrCreate(['server_id' => $server->id, 'variable_id' => $variable->id], ['variable_value' => $value]);
        }
    }

    private function clean(Change $change): void
    {
        $all = array_map(strval(...), array_keys($this->files->in('/.versions')));
        if (in_array((string) $change->id, $all, true)) {
            $this->files->remove(count($all) === 1 ? '.versions' : $change->folder());
        }
    }

    private function eulaAccepted(): bool
    {
        return $this->files->has('eula.txt') && preg_match('/^\s*eula\s*=\s*true\s*$/mi', $this->files->text('eula.txt')) === 1;
    }

    private function state(): string
    {
        return (string) (json_decode((string) json_encode(Daemon::server($this->server)->details()), true)['state'] ?? 'offline');
    }

    /** @param array<string, mixed> $facts */
    private function remember(Change $change, array $facts): void
    {
        $change->data = array_filter($facts + $change->data, fn (mixed $x): bool => $x !== null);
    }
}
