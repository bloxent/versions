<?php
// Bedrock: what is read from archives, worlds and answers, also from hostile ones. Asks nobody. Usage, inside a panel: php bedrock.php
use Versions\{Bedrock, Eggs, Listen, Minecraft, Outside, Refused, Release, Software, Sources};

require '/app/vendor/autoload.php';
$app = require '/app/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if (! class_exists(Bedrock::class)) {
    spl_autoload_register(fn (string $c) => str_starts_with($c, 'Versions\\') && is_file($f = dirname(__DIR__).'/php/'.substr($c, 9).'.php') ? require $f : null);
}
$wrong = $asked = 0;
$is = function (string $name, mixed $want, mixed $got) use (&$wrong, &$asked): void {
    $asked++;
    if ($want !== $got) { $wrong++; echo "WRONG $name: wanted ".json_encode($want).', got '.json_encode($got)."\n"; }
};
$says = function (callable $do): mixed {
    try { return $do(); } catch (Refused $no) { return 'refused '.$no->getMessage(); } catch (RuntimeException) { return 'broken'; }
};

foreach (['LD_LIBRARY_PATH=. ./bedrock_server' => true, './bedrock_server' => true, 'bedrock_server' => true, './bedrock_server_old' => false, 'java -jar server.jar' => false, './my-bedrock_server' => false, '' => false] as $startup => $want) {
    $is("runs: $startup", $want, Bedrock::runs((string) $startup));
}
foreach (['1.26.10.4' => true, '1.26.10' => false, '1.26.10.4.1' => false, '1.26.10.x' => false, "1.26.10.4\n" => false, '../1.2.3.4' => false, '99999.1.1.1' => false] as $number => $want) {
    $is('number '.json_encode($number), $want, Bedrock::number((string) $number));
}
foreach ([['1.26.10.4', '1.26.71.1', -1], ['1.26.71.1', '1.26.9.40', 1], ['1.26.10.4', '1.26.10.4', 0], ['1.26.10.4', '1.26.10.10', -1]] as [$a, $b, $want]) { $is("order $a $b", $want, Minecraft::compare($a, $b)); }

// level.dat
$level = fn (int ...$all): string => "\x0a\x00\x00junk\x09\x15\x00lastOpenedWithVersion\x03".pack('V', count($all)).pack('V*', ...$all)."\x00";
$is('opened with', '1.26.10.4', Bedrock::told($level(1, 26, 10, 4, 0)));
foreach (['nothing' => '', 'no such list' => 'lastOpenedWithVersion', 'too short' => $level(1, 26), 'cut off' => substr($level(1, 26, 10, 4, 0), 0, 40), 'huge numbers' => $level(4_000_000_000, 1, 1, 1, 0), 'huge count' => "\x09\x15\x00lastOpenedWithVersion\x03\xff\xff\xff\x7f"] as $name => $data) {
    $is("level.dat, $name", null, Bedrock::told($data));
}
$is('packs of that release', [true, true, false, true], [Bedrock::fits('1.26.71.1', ['vanilla', 'vanilla_1.26.71', 'mine']), Bedrock::fits('1.26.10.4', ['vanilla_1.26.10', 'vanilla_1.21.130']), Bedrock::fits('1.26.10.4', ['vanilla_1.26.70']), Bedrock::fits('1.26.10.4', [])]);

// The archive
$zip = function (array $all, ?callable $more = null): string {
    $path = tempnam('/tmp', 'bdz');
    $zip = new ZipArchive;
    $zip->open($path, ZipArchive::OVERWRITE);
    foreach ($all as $name => $text) { $zip->addFromString((string) $name, $text); }
    $more === null || $more($zip);
    $zip->close();

    return $path;
};
$good = ['bedrock_server' => 'program', 'server.properties' => "server-port=19132\n# server-public-ip=\n", 'allowlist.json' => '[]', 'permissions.json' => '[]', 'behavior_packs/vanilla/manifest.json' => '{}', 'behavior_packs/vanilla_1.26.70/manifest.json' => '{}',
    'resource_packs/vanilla/manifest.json' => '{}', 'config/default/permissions.json' => '{}', 'data/a/b' => 'x', 'data/c' => 'y'];
$look = function (array $all, ?callable $more = null) use ($zip, $says): mixed {
    $path = $zip($all, $more);
    try { return $says(fn () => Bedrock::inspect($path)); } finally { unlink($path); }
};
$found = $look($good);
$is('units', ['bedrock_server', 'server.properties', 'allowlist.json', 'permissions.json', 'behavior_packs/vanilla', 'behavior_packs/vanilla_1.26.70', 'resource_packs/vanilla', 'config/default/permissions.json', 'data'], $found['units'] ?? $found);
$is('folders that people share are never one', $found['units'] ?? $found, $look($good, function (ZipArchive $z): void { foreach (['behavior_packs', 'config', 'config/default'] as $folder) { $z->addEmptyDir($folder); } })['units'] ?? null);
$is('program and address', [7, true], [$found['program'] ?? null, $found['address'] ?? null]);
$is('an older one asks for no address', false, $look(['server.properties' => "server-port=19132\n"] + $good)['address'] ?? null);
foreach (['../evil' => 'x', '/etc/passwd' => 'x', 'data/../../evil' => 'x', 'data\\..\\evil' => 'x', './x' => 'x', 'data//x' => 'x', Release::ARCHIVE => 'x', str_repeat('a', 401) => 'x'] as $name => $text) {
    $is('hostile name '.json_encode(substr((string) $name, 0, 30)), 'refused check', $look($good + [$name => $text]));
}
$is('a link', 'refused check', $look($good + ['data/link' => '/etc/passwd'], fn (ZipArchive $z) => $z->setExternalAttributesName('data/link', ZipArchive::OPSYS_UNIX, 0120777 << 16)));
foreach (['bedrock_server', 'server.properties', 'behavior_packs/vanilla/manifest.json', 'resource_packs/vanilla/manifest.json'] as $gone) { $is("without $gone", 'refused check', $look(array_diff_key($good, [$gone => 0]))); }
$is('an empty program', 'refused check', $look(['bedrock_server' => ''] + $good));
$no = tempnam('/tmp', 'bdz'); file_put_contents($no, 'not an archive');
$is('no archive', 'refused check', $says(fn () => Bedrock::inspect($no))); unlink($no);

// Modules of scripts
$is('modules added by hand stay', ['@minecraft/server', '@minecraft/common', '@minecraft/server-net'], json_decode((string) Bedrock::modules('{"allowed_modules":["@minecraft/server","@minecraft/common"]}', '{"allowed_modules":["@minecraft/server","@minecraft/server-net"]}'), true)['allowed_modules'] ?? null);
$is('and what else the owner wrote there', '{"allowed_modules":["a"],"new":1,"mine":2}', json_encode(json_decode((string) Bedrock::modules('{"allowed_modules":["a"],"new":1}', '{"allowed_modules":["a"],"new":0,"mine":2}'), true)));
foreach (['nothing more' => ['{"allowed_modules":["a","b"]}', '{"allowed_modules":["a"]}'], 'no json' => ['{', '{"allowed_modules":["x"]}'], 'old is no json' => ['{"allowed_modules":["a"]}', 'x'], 'no list' => ['{"allowed_modules":["a"]}', '{"allowed_modules":"x"}'], 'strange names' => ['{"allowed_modules":["a"]}', '{"allowed_modules":[1,["x"],"a\nb",null]}']] as $name => [$new, $old]) {
    $is("modules, $name", null, Bedrock::modules($new, $old));
}

// The address players are told
$is('address written', ["server-public-ip=8.8.8.8\na=b\n", true], Bedrock::address("a=b\n", '8.8.8.8'));
$is('address filled in', ["a=b\nserver-public-ip=8.8.8.8\n", true], Bedrock::address("a=b\nserver-public-ip=\n", '8.8.8.8'));
$is('address filled in, with the line ends of Windows', ["a=b\r\nserver-public-ip=8.8.8.8\r\nc=d\r\n", true], Bedrock::address("a=b\r\nserver-public-ip=\r\nc=d\r\n", '8.8.8.8'));
$is('address of a person stays', [null, true], Bedrock::address("server-public-ip=9.9.9.9\n", '8.8.8.8'));
$is('address in a remark is none', ["server-public-ip=8.8.8.8\n# server-public-ip=1.1.1.1", true], Bedrock::address('# server-public-ip=1.1.1.1', '8.8.8.8'));
$is('no address', [null, false], Bedrock::address("a=b\n", null));
[$new] = Bedrock::address("a=b\r\nc=d\r\n", '8.8.8.8');
$is('and taken back', "a=b\r\nc=d\r\n", Listen::undone((string) $new, Listen::changed("a=b\r\nc=d\r\n", (string) $new)));
foreach ([['8.8.4.4', '10.0.0.1', '8.8.4.4'], [null, '10.0.0.1', '10.0.0.1'], ['play.example.com', '10.0.0.1', null], ['play.example.com', '8.8.8.8', '8.8.8.8'], [null, '0.0.0.0', null], ['', '127.0.0.1', null], [null, '::', null], [null, '2001:4860:4860::8888', '2001:4860:4860::8888'], [null, null, null], ["8.8.8.8\nx=y", '0.0.0.0', null]] as [$alias, $ip, $want]) {
    $is('reachable '.json_encode([$alias, $ip]), $want, Bedrock::reachable($alias, $ip));
}

// Mojang's answers
$links = fn (array $all): array => ['result' => ['links' => $all]];
$link = fn (string $type, mixed $url): array => ['downloadType' => $type, 'downloadUrl' => $url];
$is('versions', [['id' => '1.26.71.1', 'stable' => true, 'java' => null], ['id' => '1.27.0.22', 'stable' => false, 'java' => null]], Sources::bedrockVersions($links([
    $link('serverBedrockWindows', 'https://www.minecraft.net/bedrockdedicatedserver/bin-win/bedrock-server-9.9.9.9.zip'), $link('serverBedrockPreviewLinux', 'https://www.minecraft.net/x/bedrock-server-1.27.0.22.zip'), $link('serverBedrockLinux', 'https://www.minecraft.net/x/bedrock-server-1.26.71.1.zip')])));
foreach (['empty' => [], 'other shape' => ['result' => 'x'], 'no lists' => ['result' => ['links' => ['x', 1, null]]], 'hostile number' => $links([$link('serverBedrockLinux', 'https://e.example/bedrock-server-..zip'), $link('serverBedrockLinux', ['x'])])] as $name => $answer) {
    $is("versions, $name", 'broken', $says(fn () => Sources::bedrockVersions($answer)));
}
$sum = base64_encode(md5('x', true));
$is('file', ['url' => 'u', 'size' => 2_000_000, 'algo' => 'md5', 'hash' => md5('x'), 'at' => '2026-04-13T19:24:28+00:00', 'channel' => 'stable'], array_replace(Sources::bedrockFile('u', 'stable', '2000000', $sum, 'Mon, 13 Apr 2026 19:24:28 GMT')));
foreach ([['', $sum], ['12', $sum], ['2000000', ''], ['2000000', 'abc'], ['-5', $sum]] as [$size, $bad]) { $is("file $size $bad", 'broken', $says(fn () => Sources::bedrockFile('u', 'stable', $size, $bad, ''))); }
foreach (['bücher.example', 'www.mіnecraft.net', 'a', 'a b.example', 'x..example', '-a.example', 'localhost', '1.2.3'] as $host) { $is("host $host", 'broken', $says(fn () => Outside::to("https://$host/x") === null)); }

// Which server is offered what
$egg = function (string $startup, array $variables = [], string $name = 'Game'): Pterodactyl\Models\Egg {
    $egg = (new Pterodactyl\Models\Egg)->forceFill(['id' => 987654321, 'name' => $name, 'startup' => $startup, 'docker_images' => []]);
    $egg->exists = true;
    $egg->setRelation('variables', collect(array_map(fn (string $v) => (new Pterodactyl\Models\EggVariable)->forceFill(['env_variable' => $v, 'user_editable' => true, 'rules' => 'required|string|between:1,20', 'default_value' => 'latest']), $variables)));

    return $egg;
};
$eggs = new Eggs;
$bds = $egg('LD_LIBRARY_PATH=. ./bedrock_server', ['BEDROCK_VERSION'], 'Vanilla Bedrock');
$is('a Bedrock server is offered Bedrock only', ['bedrock'], $eggs->offered($bds));
$is('a Java server never', false, in_array('bedrock', $eggs->offered($egg('java -jar server.jar')), true));
$is('kind and installer', ['bedrock', 'bedrock', 'bedrock'], [$eggs->kind($bds), $eggs->installs($bds), $eggs->installs($egg('./bedrock_server', [], 'Something'))]);
$is('fits', [true, false, false], [$eggs->fits($bds, $bds->startup, Software::find('bedrock')), $eggs->fits($bds, $bds->startup, Software::find('vanilla')), $eggs->fits($egg('java -jar server.jar'), 'java -jar server.jar', Software::find('bedrock'))]);
$is('the egg is told the version', ['BEDROCK_VERSION' => '1.26.10.4'], $eggs->versionVariables($bds, Software::find('bedrock'), '1.26.10.4', '1.26.10.4'));
$is('but not a preview, which its script would not find', [], $eggs->versionVariables($bds, Software::find('bedrock'), '1.27.0.22', '1.27.0.22', false));
echo "$asked asked, $wrong wrong\n";
exit($wrong > 0 ? 1 : 0);
