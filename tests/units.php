<?php
// What calculates and parses. Usage, inside a panel that has the extension: php units.php [folder with real jars, named <software>-<version>.jar]
require '/app/vendor/autoload.php';
$app = require '/app/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if (! class_exists(Versions\Minecraft::class)) {
    spl_autoload_register(fn (string $c) => str_starts_with($c, 'Versions\\') && is_file($f = dirname(__DIR__).'/php/'.substr($c, 9).'.php') ? require $f : null);
}
use Versions\{Jar, Minecraft, Outside, Running, Software, Sources};

$wrong = $asked = 0;
$is = function (string $name, mixed $want, mixed $got) use (&$wrong, &$asked): void {
    $asked++;
    if ($want !== $got) { $wrong++; echo "WRONG $name: wanted ".json_encode($want).', got '.json_encode($got)."\n"; }
};
foreach ([['1.21.4', '1.21.10', -1], ['26.4', '1.21.11', 1], ['26.4.1', '26.4.1', 0], ['1.21-pre1', '1.21', -1], ['1.21-rc1', '1.21-pre3', 1], ['26.4-snapshot-3', '26.4', -1], ['26.4-snapshot-3', '26.3', 1], ['24w14a', '1.21', null], ['1.9.4', '1.10.2', -1]] as [$a, $b, $want]) {
    $is("compare $a $b", $want, Minecraft::compare($a, $b));
}
foreach (['26.4.1' => 25, '26.1' => 25, '1.21.11' => 21, '1.20.5' => 21, '1.20.4' => 17, '1.18' => 17, '1.17.1' => 16, '1.16.5' => 8, '1.8.8' => 8] as $v => $java) { $is("java $v", $java, Minecraft::guessJava((string) $v)); }
foreach (['ghcr.io/pterodactyl/yolks:java_21' => 21, 'ghcr.io/pterodactyl/yolks:java_8' => 8, 'eclipse-temurin:17-jre' => 17, 'ghcr.io/pterodactyl/yolks:java_25' => 25, 'python:3.13' => null, 'byteprint-game:1' => null, 'openjdk:11' => 11] as $image => $java) { $is("image $image", $java, Minecraft::javaOf($image)); }
$is('image by label', 17, Minecraft::javaOf('registry.example/mc:latest', 'Java 17'));
$yolks = ['Java 25' => 'y:java_25', 'Java 21' => 'y:java_21', 'Java 17' => 'y:java_17', 'Java 8' => 'y:java_8'];
$is('image for 21', 'y:java_21', Minecraft::imageFor($yolks, 21, null)['image']);
$is('image for 16', 'y:java_17', Minecraft::imageFor($yolks, 16, null)['image']);
$is('image for old', 'y:java_8', Minecraft::imageFor($yolks, 8, 16)['image']);
$is('no image', null, Minecraft::imageFor(['Java 8' => 'y:java_8'], 21, null));
$is('newest forge', 8, Minecraft::newestJava('forge', '1.16.5')); $is('newest paper', 16, Minecraft::newestJava('paper', '1.16.5')); $is('newest none', null, Minecraft::newestJava('paper', '1.17')); $is('newest proxy', null, Minecraft::newestJava('velocity', '1.1.9'));
$is("no much newer Java for Forge of 1.20.1", [21, 21, null, null], [Minecraft::newestJava("forge", "1.20.1"), Minecraft::newestJava("mohist", "1.20.1"), Minecraft::newestJava("forge", "1.21.1"), Minecraft::newestJava("paper", "1.20.1")]);
foreach (['21.1.100' => '1.21.1', '21.0.5-beta' => '1.21', '20.4.237' => '1.20.4', '26.4.1.5-beta' => '26.4.1', '26.4.0.34-beta' => '26.4', '26.1.0.0-alpha.1+snapshot-1' => null, '0.25w14craftmine.3-beta' => null] as $id => $game) { $is("neoforge $id", $game, Sources::neoforgeGame((string) $id)); }
// The starter of Fabric against the one with a published sum.
$zip = function (array $files): string {
    $path = tempnam(sys_get_temp_dir(), 'v');
    $zip = new ZipArchive;
    $zip->open($path, ZipArchive::OVERWRITE);
    foreach ($files as $name => $content) { $zip->addFromString($name, $content); }
    $zip->close();
    $body = file_get_contents($path);
    unlink($path);

    return $body;
};
$known = ['META-INF/MANIFEST.MF' => 'Main-Class: x', 'x.class' => 'code'];
$names = ['install.properties' => "fabric-loader-version=0.20.1\ngame-version=26.3"];
$published = $zip($known);
foreach ([
    'the same' => [true, $zip($known + $names)],
    'other code' => [false, $zip(['x.class' => 'evil'] + $known + $names)],
    'one file more' => [false, $zip($known + $names + ['y.class' => 'evil'])],
    'one file less' => [false, $zip(['x.class' => 'code'] + $names)],
    'another version' => [false, $zip($known + ['install.properties' => "fabric-loader-version=0.20.1\ngame-version=26.2"])],
    'one line more' => [false, $zip($known + ['install.properties' => $names['install.properties']."\nx=y"])],
    'no version' => [false, $published],
    'a web page' => [false, '<html>'],
] as $name => [$want, $body]) { $is("starter: $name", $want, Jar::isStarter($body, $published, '26.3', '0.20.1')); }
// An answer that sends on, or only a part of a file, is never taken for the file.
foreach ([200 => 'fine', 204 => null, 206 => null, 302 => null, 304 => null, 404 => null] as $code => $want) {
    Illuminate\Support\Facades\Http::swap(new Illuminate\Http\Client\Factory);
    Illuminate\Support\Facades\Http::fake(['*' => Illuminate\Support\Facades\Http::response('fine', $code, ['Location' => 'https://example.com/'])]);
    try { $got = Outside::read('https://meta.fabricmc.net/x'); } catch (Throwable) { $got = null; }
    $is("answer $code", $want, $got);
}
Illuminate\Support\Facades\Http::swap(new Illuminate\Http\Client\Factory);
$is('changes', ['Update ASM to 9.11.1', 'Rework map'], Sources::changes("Updated Upstream (Paper)\n\nPaper Changes:\nPaperMC/Paper@26e0e634 Update ASM to 9.11.1 PaperMC/Paper#14493\nPaperMC/Paper@26549c05 Rework map\n"));
$is('change, one line', ['Fix it'], Sources::changes("Fix it (#1)\n\nCo-authored-by: Somebody <a@example.test>"));
$is('history new', '83', Running::history('{"currentVersion":"26.4.1-83-main@54df8c5 (MC: 26.4.1)"}', '26.4.1'));
$is('history old', '196', Running::history('{"currentVersion":"git-Paper-196 (MC: 1.20.1)"}', '1.20.1'));
$is('history of another version', null, Running::history('{"currentVersion":"git-Paper-196 (MC: 1.20.1)"}', '1.21'));
$is('history broken', null, Running::history('{', '1.21'));
$is('arguments neoforge', ['software' => 'neoforge', 'name' => 'NeoForge', 'version' => '1.21.1', 'build' => '21.1.100'], Running::arguments('-DlibraryDirectory=libraries --add-modules x libraries/net/neoforged/neoforge/21.1.100/neoforge-21.1.100-server.jar'));
$is('arguments forge', ['software' => 'forge', 'name' => 'Forge', 'version' => '1.20.1', 'build' => '1.20.1-47.2.0'], Running::arguments('x libraries/net/minecraftforge/forge/1.20.1-47.2.0/forge-1.20.1-47.2.0-server.jar'));
$is('arguments other', null, Running::arguments('-Xmx1G'));
$s = fn (string $id): Software => Software::find($id);
foreach ([['plugins', 'paper', 'purpur', 'same'], ['plugins', 'paper', 'folia', 'maybe'], ['plugins', 'paper', 'fabric', 'lost'], ['plugins', 'paper', 'velocity', 'lost'], ['plugins', 'velocity', 'waterfall', 'lost'], ['mods', 'fabric', 'quilt', 'same'], ['mods', 'fabric', 'neoforge', 'lost'], ['mods', 'forge', 'mohist', 'maybe'], ['mods', 'paper', 'paper', 'lost']] as [$folder, $a, $b, $want]) { $is("addons $folder $a $b", $want, Software::addons($folder, $s($a), $s($b))); }
$is('addons from unknown', 'maybe', Software::addons('plugins', null, $s('paper')));
foreach (['10.0.0.1' => false, '127.0.0.1' => false, '::ffff:192.168.1.1' => false, '100.64.0.1' => false, '1.1.1.1' => true] as $ip => $want) { $is("public $ip", $want, Outside::isPublic((string) $ip)); }
foreach (glob(($argv[1] ?? '/nowhere').'/*.jar') as $jar) {
    [$software, $version] = explode('-', basename($jar, '.jar'), 2) + [1 => ''];
    $found = Jar::read($jar);
    $is('jar '.basename($jar), [$software, $version], [$found['software'], $found['version'] ?? '']);
    echo '  ', basename($jar), ' ', json_encode($found), "\n";
}
$is('no jar', null, Jar::read(__FILE__)['software']);
// What a killed worker left on the panel goes with the next file: only ours, and only when nobody can be at work with it any more.
$dir = sys_get_temp_dir();
[$left, $busy] = [tempnam($dir, 'versions'), tempnam($dir, 'versions')]; // named as this PHP names them
foreach ([$left => 4000, $busy => 600, "$dir/versions-other.txt" => 4000] as $file => $age) { touch($file, time() - $age); }
symlink("$dir/versions-other.txt", "$dir/versionsLNK123");
$mine = Versions\Scratch::make();
$is('left files', [false, true, true, true], [file_exists($left), file_exists($busy), file_exists("$dir/versions-other.txt"), is_link("$dir/versionsLNK123")]);
Versions\Scratch::drop("$dir/versions-other.txt");
Versions\Scratch::drop($mine);
$is('dropped by name', [true, false], [file_exists("$dir/versions-other.txt"), file_exists($mine)]);
array_map(unlink(...), [$busy, "$dir/versionsLNK123", "$dir/versions-other.txt"]);

// An older version also meets the config files the newer one wrote (Paper 26.3 after 26.4.1 logs an ERROR for each): the warning says so, in every language.
foreach (['ar', 'de', 'en', 'es', 'fr', 'ru', 'zh', 'zh-Hans'] as $lang) {
    $words = require dirname(__DIR__)."/resources/lang/$lang/ui.php";
    $raw = [];
    array_walk_recursive($words, function (string $text, string $key) use (&$raw): void { preg_match('/\{\d+\}|\[\d+,(\d+|\*)\]/', $text) === 1 && $raw[] = $key; });
    $is("numbers have forms of their own, the page cannot read {1} and [2,*], $lang", [], $raw);
    $is("config files, $lang", [true, true], [($words['worlds']['configs'] ?? '') !== '', ($words['plan']['configs'] ?? '') !== '']);
}

// The answers of the smaller makers, shortened.
use Versions\{Aside, Makers, Own, Since};
$sum = str_repeat('ab', 32);
$release = fn (string $tag, bool $early, array $files): array => ['tag' => $tag, 'at' => '2026-01-01T00:00:00Z', 'early' => $early, 'files' => array_map(fn (string $name, string $digest): array => ['name' => $name, 'url' => "https://github.com/x/$name", 'size' => 9, 'sum' => $digest], array_keys($files), $files)];
$one = Makers::single([$release('build/b9', false, ['BungeeCord.jar' => "sha256:$sum"]), $release('build/b10', false, ['BungeeCord.jar' => "sha256:$sum"]), $release('build/b8', false, ['BungeeCord.jar' => '']), $release('latest', false, ['BungeeCord.jar' => "sha256:$sum"])], '~^build/b(\d+)$~', 'BungeeCord.jar');
$is('single: newest first, none without a sum, none with another name', [10, 9], array_keys($one));
$arc = [$release('A', true, ["arclight-forge-26.1.2-1.1.0-S-9e.jar" => "sha256:$sum", "arclight-neoforge-26.1.2-1.1.0-S-9e.jar" => "sha256:$sum"]), $release('B', false, ["arclight-forge-1.21.1-1.0.1-8ec.jar" => "sha256:$sum", 'arclight-forge-1.20.1-1.0.6.jar' => ''])];
$is('arclight', [['26.1.2', '1.1.0-S-9e', 'beta'], ['1.21.1', '1.0.1-8ec', 'stable']], array_map(fn (string $v, array $b): array => [$v, $b[0]['id'], $b[0]['channel']], array_map(strval(...), array_keys($a = Makers::arclight('forge', $arc))), array_values($a)));
$is('arclight: another loader', ['26.1.2'], array_keys(Makers::arclight('neoforge', $arc)));
$build = fn (int $n, string $file, string $result = 'SUCCESS'): array => ['number' => $n, 'timestamp' => 1766338213765, 'result' => $result, 'artifacts' => [['fileName' => $file, 'relativePath' => "build/$file"]], 'changeSets' => [['items' => [['msg' => "Fix it (#1)\n\nmore"]]]]];
$p = Makers::pufferfish(['job' => 'Pufferfish-1.21', 'builds' => [$build(39, 'pufferfish-paperclip-1.21.10-R0.1-SNAPSHOT-mojmap.jar'), $build(38, 'pufferfish-paperclip-1.21.10-R0.1-SNAPSHOT-mojmap.jar', 'FAILURE'), $build(2, 'pufferfish-paperclip-1.21.3-R0.1-SNAPSHOT-mojmap.jar'), ['artifacts' => [['fileName' => 'pufferfish-paperclip-1.21-R1.jar', 'relativePath' => '../../x?y']]] + $build(1, 'x')]]);
$is('pufferfish', [['1.21.10', '1.21.3'], ['39'], ['Fix it'], null], [array_keys($p), array_column($p['1.21.10'], 'id'), $p['1.21.10'][0]['changes'], $p['1.21.10'][0]['file']['hash']]);
$is('leaves', [['2', 'beta'], ['1', 'stable']], array_map(fn (array $b): array => [$b['id'], $b['channel']], Makers::leaves('1.21', array_map(fn (int $n): array => ['build' => $n, 'time' => 'x', 'channel' => $n === 1 ? 'default' : 'experimental', 'changes' => [], 'downloads' => ['application' => ['name' => 'leaves-1.21.jar', 'sha256' => $sum]]], [1, 2]))));
$is('sponge', [['a', 'beta'], ['b', 'stable']], array_map(fn (array $b): array => [$b['id'], $b['channel']], Makers::sponge(['a' => ['recommended' => false], 'b' => ['recommended' => true]])));
$script = 'https://github.com/adoptium/temurin8-binaries/x https://github.com/adoptium/temurin23-binaries/y';
$is('spigot Java', [false, false, true, false], [Makers::tooNew($script, 8), Makers::tooNew($script, 21), Makers::tooNew($script, 25), Makers::tooNew('java -jar BuildTools.jar', 25)]);
$is('sponge file', 'ff', Makers::spongeFile(['assets' => [['classifier' => 'api', 'extension' => 'jar', 'downloadUrl' => 'x', 'sha1' => '00'], ['classifier' => 'universal', 'extension' => 'jar', 'downloadUrl' => 'y', 'sha1' => 'FF']]])['hash']);
$is('spigot', ['26.4.1', '1.21.10', '1.21.9', '1.8'], Makers::spigot('<a href="1.8.json">1.8.json</a><a href="1.21.9.json"><a href="1.21.10.json"><a href="26.4.1.json"><a href="26.4.1.json"><a href="latest.json"><a href="1000.json">'));
foreach (['https://example.com/a.jar' => true, 'https://sub.example.co.uk/x?y=1' => true, 'http://example.com/a.jar' => false, 'https://127.0.0.1/a' => false, 'https://[::1]/a' => false, 'https://localhost/a' => false, 'https://example.com:444/a' => false, 'https://me@example.com/a' => false, "https://example.com/a\nb" => false, 'https://2130706433/a' => false, 'https://exa_mple.com/a' => false, 'https://пример.рф/a' => false, 'file:///etc/passwd' => false] as $url => $want) { $is("own address $url", $want, Own::isAddress($url)); }
$is('mods of a hybrid', ['maybe', 'maybe', 'lost', 'maybe'], [Software::addons('mods', Software::find('forge'), Software::find('mohist')), Software::addons('mods', Software::find('youer'), Software::find('neoforge')), Software::addons('mods', Software::find('fabric'), Software::find('youer')), Software::addons('mods', Software::find('arclightfabric'), Software::find('fabric'))]);
$is('plugins between the two Minecrafts', 'lost', Software::addons('plugins', Software::find('paper'), Software::find('powernukkitx')));
$is('PowerNukkitX is asked for first', false, in_array('powernukkitx', Software::usual(), true));
$is('what the console said', ['Error: bad', 'Caused by: java.lang.X: no'], Since::said(["\e[31mError: bad\e[0m", '', 'hello', 'Caused by: java.lang.X: no', 'at a.b.C(D.java:1)']));
$is('nothing said why', ['a', 'b'], Since::said(['a', 'b']));
$is('it was up', [true, true, false], [Since::wasUp(['Done (2.426s)! For help']), Since::wasUp(['[Netty] Listening on /0.0.0.0:1']), Since::wasUp(['Starting'])]);
$is('plans know every software', [], array_values(array_diff([...Software::ids(), 'own'], json_decode(file_get_contents(dirname(__DIR__).'/plans.json'), true)['limits']['software']['of'])));
echo "$asked asked, $wrong wrong\n";
exit($wrong > 0 ? 1 : 0);
