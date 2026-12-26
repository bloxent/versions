<?php
// A whole release of Bedrock goes in and out: with real files on the node, small ones in place of Mojang's. Nothing is downloaded or started.
// Usage, inside a panel: php release.php <name of a server that is off>
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Cache, Http, Queue};
use Pterodactyl\Models\{Allocation, EggVariable, Server, Subuser, User};
use Versions\{Change, Kept, Release, ServerFiles, Steps};

require '/app/vendor/autoload.php';
$app = require '/app/bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();
$app->bind(Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class, fn () => new class { public function handle($r, $n) { return $n($r); } });
$server = Server::query()->where('name', $argv[1] ?? '')->firstOrFail();
$admin = User::query()->where('root_admin', true)->orderBy('id')->firstOrFail();
$person = User::query()->where('username', 'versionsrun-person')->firstOrFail();
Queue::fake();
Cache::setDefaultDriver('array');
config(['cache.limiter' => 'array']);
$wrong = $asked = 0;
$is = function (string $name, mixed $want, mixed $got) use (&$wrong, &$asked): void {
    $asked++;
    if ($want !== $got) { $wrong++; echo "WRONG $name: wanted ".json_encode($want).', got '.json_encode($got)."\n"; }
};
// The egg and the server belong to this run: from here on they are a Bedrock server.
$startup = 'LD_LIBRARY_PATH=. ./bedrock_server';
$server->egg->forceFill(['startup' => $startup])->save();
EggVariable::query()->forceCreate(['egg_id' => $server->egg_id, 'name' => 'Version', 'description' => '', 'env_variable' => 'BEDROCK_VERSION', 'default_value' => 'latest', 'user_viewable' => true, 'user_editable' => true, 'rules' => 'required|string|between:1,20']);
$server->forceFill(['startup' => $startup])->save();
Allocation::query()->whereKey($server->allocation_id)->update(['ip_alias' => '10.99.98.97']);
// run.setup.php finds its own by this name.
register_shutdown_function(fn () => Allocation::query()->whereKey($server->allocation_id)->update(['ip_alias' => 'versionsrun']));
$server = Server::query()->findOrFail($server->id);
$files = new ServerFiles($server);

$last = null;
$ask = function (User $who, string $how, string $path, array $body = []) use ($app, $kernel, $server, &$last): int {
    $r = Request::create("/api/client/servers/$server->uuid/extensions/versions$path", $how, server: ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'], content: $how === 'GET' ? null : json_encode((object) $body));
    $app->instance('request', $r);
    $app['auth']->forgetGuards();
    $app['auth']->guard('web')->setUser($who->fresh());
    $a = $kernel->handle($r);
    $last = json_decode($a->getContent(), true);

    return $a->getStatusCode();
};
// Mojang as these tests want it.
$down = false;
$cut = null; // armed: the node answers until it has moved something, then not any more
$sum = base64_encode(md5('x', true));
Http::fake(function ($request) use (&$down, &$cut, $sum) {
    $url = $request->url();
    if (! str_contains($url, 'minecraft')) { // the node itself answers
        if ($cut === 'away') { return Http::response('', 502); }
        if ($cut === 'armed' && str_ends_with((string) parse_url($url, PHP_URL_PATH), '/files/rename')) { $cut = 'away'; }

        return null;
    }

    return match (true) {
        $down => Http::response('', 503),
        str_contains($url, 'download/links') => Http::response(['result' => ['links' => [['downloadType' => 'serverBedrockLinux', 'downloadUrl' => 'https://www.minecraft.net/bedrockdedicatedserver/bin-linux/bedrock-server-1.26.71.1.zip'], ['downloadType' => 'serverBedrockPreviewLinux', 'downloadUrl' => 'https://www.minecraft.net/bedrockdedicatedserver/bin-linux-preview/bedrock-server-1.27.0.22.zip']]]]),
        str_contains($url, 'bin-linux/bedrock-server-1.26.71.1.zip'), str_contains($url, 'bin-linux/bedrock-server-1.26.10.4.zip'), str_contains($url, 'bin-linux-preview/bedrock-server-1.27.0.22.zip') => Http::response('', 200, ['Content-Length' => '2000000', 'Content-MD5' => $sum]),
        default => Http::response('', 404),
    };
});
$write = function (array $all) use ($files): void {
    $made = [];
    foreach ($all as $path => $text) {
        $above = '';
        foreach (array_slice(explode('/', $path), 0, -1) as $folder) {
            $above = ltrim("$above/$folder", '/');
            isset($made[$above]) || $files->folder($above);
            $made[$above] = true;
        }
        $files->write($path, $text);
    }
};
$tree = function (string $folder = '') use (&$tree, $server, $files): array {
    $all = [];
    Versions\Listing::each($server, '/'.$folder, function (array $one) use (&$all, &$tree, $folder, $files): void {
        $path = ltrim("$folder/{$one['name']}", '/');
        if ($path !== '.versions') { $all += ($one['directory'] ?? false) ? $tree($path) : [$path => $files->text($path)]; }
    });
    ksort($all);

    return $all;
};
$level = fn (int ...$all): string => "\x0a\x00\x00\x09\x15\x00lastOpenedWithVersion\x03".pack('V', count($all)).pack('V*', ...$all)."\x00";
$old = ['bedrock_server' => 'old program', 'server.properties' => "server-name=Mine\r\nlevel-name=My wörld\r\n", 'allowlist.json' => '["me"]', 'permissions.json' => '["op"]', 'release-notes.txt' => 'old notes', 'definitions/a.json' => 'old', 'gone.txt' => 'only the old one had this',
    'behavior_packs/vanilla/manifest.json' => 'old vanilla', 'behavior_packs/vanilla_1.26.10/manifest.json' => 'old', 'behavior_packs/Lanterns/manifest.json' => 'my pack', 'resource_packs/vanilla/manifest.json' => 'old', 'resource_packs/Mine/manifest.json' => 'my looks',
    'config/default/permissions.json' => '{"allowed_modules":["@minecraft/server","@minecraft/server-net"]}', 'config/default/variables.json' => '{"all":1}', 'config/default/secrets.json' => '{"token":"x"}', 'config/my-pack/variables.json' => '{"mine":1}', 'worlds/My wörld/level.dat' => $level(1, 26, 10, 4, 0), 'worlds/My wörld/db/000.ldb' => 'chunks', 'worlds/My wörld/world_behavior_packs.json' => '[1]'];
$new = ['bedrock_server' => 'the new program', 'server.properties' => "server-name=Dedicated\n# server-public-ip=\n", 'allowlist.json' => '[]', 'permissions.json' => '[]', 'release-notes.txt' => 'new notes', 'definitions/b.json' => 'new', 'packetlimitconfig.json' => 'new',
    'behavior_packs/vanilla/manifest.json' => 'new vanilla', 'behavior_packs/vanilla_1.26.70/manifest.json' => 'new', 'resource_packs/vanilla/manifest.json' => 'new', 'config/default/permissions.json' => '{"allowed_modules":["@minecraft/server","@minecraft/common"]}'];
$units = ['bedrock_server', 'server.properties', 'allowlist.json', 'permissions.json', 'release-notes.txt', 'definitions', 'packetlimitconfig.json', 'behavior_packs/vanilla', 'behavior_packs/vanilla_1.26.70', 'resource_packs/vanilla', 'config/default/permissions.json'];
$clear = function () use ($files): void {
    $all = array_map(strval(...), array_keys($files->in('/')));
    $all === [] || $files->remove(...$all);
};
$make = function (string $kind, array $data, array $steps, array $from, array $to) use ($server, $admin): Change {
    return Change::query()->create(['server_id' => $server->id, 'user_id' => $admin->id, 'user_name' => $admin->username, 'kind' => $kind, 'status' => 'running', 'steps' => $steps, 'step' => $steps[0],
        'from' => $from + ['software' => 'bedrock', 'name' => 'Bedrock Dedicated Server', 'jar' => 'bedrock_server', 'egg_id' => $server->egg_id, 'image' => $server->image, 'startup' => $server->startup, 'variables' => ['BEDROCK_VERSION' => 'latest']],
        'to' => $to + ['software' => 'bedrock', 'name' => 'Bedrock Dedicated Server'], 'data' => $data + ['zip' => true, 'jar' => false, 'was_running' => false, 'needs' => []]]);
};
$run = function (Change $change) use ($app): Change {
    for ($i = 0; $i < 10 && $change->status === 'running'; $i++) { $app->make(Steps::class)->run($change); $change->save(); }

    return $change->fresh();
};

$clear();
$is('a server without files', [200, 'none'], [$ask($admin, 'GET', '/now'), $last['state'] ?? null]);
$write($old);
$before = $tree();
$is('what runs is told by the world', [200, 'known', '1.26.10.4', 'bedrock'], [$ask($admin, 'GET', '/now'), $last['state'] ?? null, $last['version'] ?? null, $last['software'] ?? null]);
$is('the page', [200, true, ['bedrock']], [$ask($admin, 'GET', '/'), $last['fits'] ?? null, array_column($last['software'] ?? [], 'id')]);
$is('the versions', [200, ['1.26.71.1', '1.27.0.22'], '1.26.71.1'], [$ask($admin, 'GET', '/software/bedrock'), array_column($last['versions'] ?? [], 'id'), $last['suggest'] ?? null]);
$is('an older one by its number', [200, 'stable'], [$ask($admin, 'GET', '/software/bedrock/1.26.10.4'), $last['builds'][0]['channel'] ?? null]);
$is('one that is not there', [404, 'gone'], [$ask($admin, 'GET', '/software/bedrock/1.2.3.4'), $last['stop'] ?? null]);
foreach (['1.26.10', '..', '1.26.10.4.zip', '1.26.10.4%0A'] as $bad) { $is("number $bad", 404, $ask($admin, 'GET', "/software/bedrock/$bad")); }
$is('no Java software here', 404, $ask($admin, 'GET', '/software/paper'));
$down = true;
$is('Mojang away', [503, 'down'], [$ask($admin, 'GET', '/software/bedrock/1.26.20.20'), $last['stop'] ?? null]);
$down = false;
$wish = ['software' => 'bedrock', 'version' => '1.26.71.1', 'build' => '1.26.71.1'];
$is('the summary', [200, null, 'keep', 'newer', '1.26.10.4', true, []], [$ask($admin, 'POST', '/plan', $wish), $last['java'] ?? null, $last['world'] ?? null, $last['worlds'] ?? null, $last['held'] ?? null, $last['agree'] ?? null, $last['stops'] ?? null]);
$ask($admin, 'POST', '/plan', ['version' => '1.26.10.4', 'build' => '1.26.10.4'] + $wish);
$is('the same version leaves the world alone', [null, 'fine'], [$last['world'] ?? null, $last['worlds'] ?? null]);
$ask($admin, 'POST', '/plan', ['version' => '1.27.0.22', 'build' => '1.27.0.22'] + $wish);
$is('a preview is said to be one', 'beta', $last['channel'] ?? null);
// Which world is played: told also with spaces around the name, and said when it cannot be told.
foreach (["level-name = My wörld\n" => ['keep', false], "level-name=../My wörld\n" => [null, true], "level-name=Not yet there\n" => [null, false]] as $line => $want) {
    $files->write('server.properties', $line);
    $ask($admin, 'POST', '/plan', $wish);
    $is('the world of '.trim($line), $want, [$last['world'] ?? null, $last['unseen'] ?? null]);
}
$files->write('server.properties', $old['server.properties']);
$was = $server->disk;
$server->forceFill(['disk' => 5])->save();
$ask($admin, 'POST', '/plan', $wish);
$is('no room for all its files', true, in_array('disk', $last['stops'] ?? [], true));
$server->forceFill(['disk' => $was])->save();
foreach ([[], ['agree' => false]] as $no) { $is('without a yes to the licence', ['agree', 0], [$ask($admin, 'POST', '/changes', $wish + $no) === 200 ? 'started' : $last['stop'] ?? null, Change::query()->where('server_id', $server->id)->count()]); }
$is('a yes that is none', 422, $ask($admin, 'POST', '/changes', $wish + ['agree' => 'perhaps']));
$sub = Subuser::query()->forceCreate(['user_id' => $person->id, 'server_id' => $server->id, 'permissions' => ['ext.versions.view', 'ext.versions.change', 'file.create', 'file.update', 'file.delete', 'startup.update']]);
$is('without the right to pack', [200, ['file.archive']], [$ask($person, 'POST', '/plan', $wish), $last['rights'] ?? null]);
$is('and it does not start', 403, $ask($person, 'POST', '/changes', $wish + ['agree' => true]));
$sub->forceFill(['permissions' => ['ext.versions.view']])->save();
$is('only looking', [200, 403, 403], [$ask($person, 'GET', '/software/bedrock/1.26.10.4'), $ask($person, 'POST', '/plan', $wish), $ask($person, 'POST', '/changes', $wish + ['agree' => true])]);
$sub->delete();
$is('a stranger', 404, $ask($person, 'GET', '/software/bedrock'));
$is('it starts', 200, $ask($admin, 'POST', '/changes', $wish + ['agree' => true]));
$started = Change::runningOn($server);
$is('with these steps', ['fetch', 'check', 'unpack', 'stop', 'world', 'swap'], $started->steps);
$is('and only one at a time', 409, $ask($admin, 'POST', '/changes', $wish + ['agree' => true]));
$started->delete();

// What comes is not what was said: Mojang is asked anew the next time, instead of believing the old sum for a week.
$loose = $make('change', [], ['fetch', 'check'], [], ['version' => '1.26.71.1', 'build' => '1.26.71.1']);
$ask($admin, 'GET', '/software/bedrock/1.26.71.1');
$known = Cache::has('versions:bedrock:file:1.26.71.1');
$app->make(Steps::class)->run($loose);
$is('a file of another size is not taken, and what was said is forgotten', [true, false, 'fetch', false], [$known, Cache::has('versions:bedrock:file:1.26.71.1'), $loose->step, $files->has($loose->folder().'/new/'.Release::ARCHIVE)]);
$loose->data = ['here' => $stale = Versions\Scratch::make()] + $loose->data;
$app->make(Steps::class)->run($loose);
$is('what a killed worker had left of it on the panel is gone, and the new one too', [false, false], [file_exists($stale), file_exists($loose->data['here'])]);
$loose->delete();
$files->remove('.versions');

// The swap itself, with small files in place of Mojang's.
$ready = function (array $more = [], array $steps = ['world', 'swap']) use ($make, $write, $new, $units): Change {
    $change = $make('change', $more + ['brought' => $units, 'program' => strlen($new['bedrock_server']), 'address' => true, 'world' => ['action' => 'keep', 'name' => 'worlds/My wörld']], $steps, ['version' => '1.26.10.4', 'program' => 11], ['version' => '1.26.71.1', 'build' => '1.26.71.1', 'variables' => ['BEDROCK_VERSION' => '1.26.71.1']]);
    $write(array_combine(array_map(fn (string $path): string => $change->folder()."/new/$path", array_keys($new)), $new));

    return $change;
};
$one = $run($ready());
$kept = "worlds/My wörld_before_$one->id";
$is('done', ['done', null, true], [$one->status, $one->note, $one->kept]);
$after = $tree();
$is('new files', ['the new program', 'new notes', 'new', 'new vanilla', 'new'], [$after['bedrock_server'] ?? null, $after['release-notes.txt'] ?? null, $after['definitions/b.json'] ?? null, $after['behavior_packs/vanilla/manifest.json'] ?? null, $after['packetlimitconfig.json'] ?? null]);
$is('nothing old among them', false, isset($after['definitions/a.json']));
foreach (['allowlist.json', 'permissions.json', 'behavior_packs/Lanterns/manifest.json', 'resource_packs/Mine/manifest.json', 'config/default/variables.json', 'config/default/secrets.json', 'config/my-pack/variables.json', 'worlds/My wörld/level.dat', 'worlds/My wörld/db/000.ldb', 'worlds/My wörld/world_behavior_packs.json', 'gone.txt'] as $path) { $is("stays: $path", $before[$path], $after[$path] ?? null); }
$is('settings with the address', "server-public-ip=10.99.98.97\n".$before['server.properties'], $after['server.properties'] ?? null);
$is('the module added by hand stays', ['@minecraft/server', '@minecraft/common', '@minecraft/server-net'], json_decode($after['config/default/permissions.json'] ?? '', true)['allowed_modules'] ?? null);
$is('the world from before', [$before['worlds/My wörld/level.dat'], $before['worlds/My wörld/db/000.ldb']], [$after["$kept/level.dat"] ?? null, $after["$kept/db/000.ldb"] ?? null]);
$is('no leftovers', [['old'], [], '1.26.71.1'], [array_map(strval(...), array_keys($files->in('.versions/'.$one->id))), array_values(array_filter(array_keys($files->in('/')), fn (string|int $n): bool => str_contains((string) $n, 'archive'))), $server->fresh()->resolvedVariables()->firstWhere('env_variable', 'BEDROCK_VERSION')->server_value]);
$is('what runs is told by our own change', '1.26.71.1', $ask($admin, 'GET', '/now') === 200 ? $last['version'] : $last);
$is('the kept world is listed', [[$kept, 'before', true]], array_map(fn (array $k): array => [$k['name'], $k['why'], $k['needed']], (new Kept($server->fresh()))->all()));

// A person goes on: another pack, a changed setting, a world played further.
$write(['behavior_packs/Later/manifest.json' => 'later', 'server.properties' => str_replace('Mine', 'Renamed', $after['server.properties']), 'worlds/My wörld/db/000.ldb' => 'played']);
$is('the way back', [200, 'restore', 'fine', '1.26.10.4', []], [$ask($admin, 'GET', '/back'), $last['world'] ?? null, $last['worlds'] ?? null, $last['to']['version'] ?? null, $last['stops'] ?? null]);
$is('back is started', 200, $ask($admin, 'POST', '/back'));
$back = $run(Change::runningOn($server));
$is('went back', ['done', null], [$back->status, $back->note]);
$again = $tree();
$aside = "worlds/My wörld_after_$back->id";
$want = ['server.properties' => str_replace('Mine', 'Renamed', $before['server.properties']), 'behavior_packs/Later/manifest.json' => 'later'] + $before;
ksort($want);
$is('all as before, except what the person did', $want, array_filter($again, fn (string $p): bool => ! str_starts_with($p, $aside), ARRAY_FILTER_USE_KEY));
$is('the played world is kept', 'played', $again["$aside/db/000.ldb"] ?? null);
$is('and told right', ['1.26.10.4', 'latest'], [$ask($admin, 'GET', '/now') === 200 ? $last['version'] : $last, $server->fresh()->resolvedVariables()->firstWhere('env_variable', 'BEDROCK_VERSION')->server_value]);

$is('and needed for the next way back', [[$aside, 'after', true]], array_map(fn (array $k): array => [$k['name'], $k['why'], $k['needed']], (new Kept($server->fresh()))->all()));

// A second way back leads to the new release again.
$ask($admin, 'POST', '/back', ['older' => true]);
$forth = $run(Change::runningOn($server));
$is('and forth again', ['done', 'the new program', 'played', 'my pack'], [$forth->status, $files->text('bedrock_server'), $files->text('worlds/My wörld/db/000.ldb'), $files->text('behavior_packs/Lanterns/manifest.json')]);

// Stopped anywhere: everything as it was.
Change::query()->where('server_id', $server->id)->delete();
$clear();
$write($old);
foreach (['before anything moved' => 0, 'when the old files are out' => 1, 'when half of the new ones are in' => 2, 'when all are in' => 3] as $where => $far) {
    $change = $ready(steps: ['swap', 'start', 'watch']);
    $change->data = array_diff_key($change->data, ['world' => 0]) + ['swapping' => true];
    if ($far > 0) {
        $list = Release::units($files, $units, []);
        $change->data = $change->data + ['units' => $list];
        $release = new Release($files, $list, $change->folder().'/old', $change->folder().'/new');
        $files->folder($change->folder().'/old');
        $release->putAside();
        $change->data = ['cleared' => true] + $change->data;
        if ($far === 2) { $files->moveAll([['from' => $change->folder().'/new/bedrock_server', 'to' => 'bedrock_server'], ['from' => $change->folder().'/new/behavior_packs/vanilla', 'to' => 'behavior_packs/vanilla']]); }
        if ($far === 3) { $release->bringIn(); }
    }
    $change->save();
    (fn () => $this->undo($change, 'failed', 'swap'))->call((function () use ($app, $server, $files) { $steps = $app->make(Steps::class); (function () use ($server, $files) { $this->server = $server->fresh(); $this->files = $files; })->call($steps); return $steps; })());
    $change->save();
    $is("given up $where", ['failed', 'swap', $before], [$change->fresh()->status, $change->fresh()->note, $tree()]);
    $is("and nothing left, $where", false, $files->has('.versions'));
}
// The node goes away after every single move on the way back: what is back already is not taken for something that came in.
$change = $ready(steps: ['swap', 'start', 'watch']);
$list = Release::units($files, $units, ['gone.txt', 'definitions']);
$change->data = ['swapping' => true, 'units' => $list, 'cleared' => true] + array_diff_key($change->data, ['world' => 0]);
$files->folder($change->folder().'/old');
$release = new Release($files, $list, $change->folder().'/old', $change->folder().'/new');
$release->putAside();
$release->bringIn();
$steps = $app->make(Steps::class);
$steps->giveUp($change, 'failed', 'swap');
for ($i = 0; $i < 10 && $change->status === 'running'; $i++) { $cut = 'armed'; $app->make(Steps::class)->run($change); $change->save(); }
$cut = null;
$is('put back in many tries', ['failed', 'swap', true, $before], [$change->status, $change->note, $i > 2, $tree()]);
$files->has('.versions') && $files->remove('.versions');

// A worker that dies in the middle: the same step again brings it to its end.
$change = $ready(steps: ['swap']);
$change->data = ['swapping' => true, 'units' => $list = Release::units($files, $units, [])] + array_diff_key($change->data, ['world' => 0]);
$change->save();
$files->folder($change->folder().'/old');
$files->moveAll([['from' => 'bedrock_server', 'to' => $change->folder().'/old/bedrock_server']]);
$change = $run($change);
$is('gone on after a stop in the middle', ['done', 'the new program', 'old program', 'my pack'], [$change->status, $files->text('bedrock_server'), $files->text($change->folder().'/old/bedrock_server'), $files->text('behavior_packs/Lanterns/manifest.json')]);

// The list of who may join had another name in older releases: whichever is there stays, and no empty one comes beside it.
$clear();
$is('no list yet: it comes', ['allowlist.json', 'whitelist.json', 'x'], Release::units($files, ['allowlist.json', 'whitelist.json', 'x'], []));
foreach (['whitelist.json', 'allowlist.json'] as $list) {
    $files->write($list, '["me"]');
    $is("with $list both names are left alone", ['x'], Release::units($files, ['allowlist.json', 'whitelist.json', 'x'], ['whitelist.json']));
    $files->remove($list);
}

// A server that never had any: also the settings of the release come in, and go again.
Change::query()->where('server_id', $server->id)->delete();
$clear();
$change = $ready(['world' => null], ['swap']);
$change->data = array_filter($change->data);
$first = $run($change);
$is('first files', ['done', "server-public-ip=10.99.98.97\n".$new['server.properties'], '[]'], [$first->status, $files->text('server.properties'), $files->text('allowlist.json')]);
Change::query()->where('server_id', $server->id)->delete();
$clear();
echo "$asked asked, $wrong wrong\n";
exit($wrong > 0 ? 1 : 0);
