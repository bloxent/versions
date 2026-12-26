<?php
// What runs every minute costs one question while nothing waits, and still does its work when something does. Writes to a table in memory only.
// Run in a panel container, from a copy of this folder: timeout 120 php tests/schedule.php
declare(strict_types=1);

require '/app/vendor/autoload.php';
spl_autoload_register(static fn (string $c) => str_starts_with($c, 'Versions\\') && is_file($f = dirname(__DIR__).'/php/'.str_replace('\\', '/', substr($c, 9)).'.php') ? require $f : null);
$app = require '/app/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\{Bus, DB};

config(['database.connections.wire' => ['driver' => 'sqlite', 'database' => ':memory:'], 'database.default' => 'wire']);
$wrong = $asked = $queries = 0;
DB::listen(function () use (&$queries): void { $queries++; });
$is = function (string $name, mixed $want, mixed $got) use (&$wrong, &$asked): void {
    $asked++;
    if ($want !== $got) { $wrong++; echo "WRONG $name: wanted ".json_encode($want).', got '.json_encode($got)."\n"; }
};
$ask = function (Closure $what) use (&$queries): array {
    Bus::fake();
    $queries = 0;
    $said = $what();

    return [$said, $queries, count(Bus::dispatched(Versions\Work::class))];
};
$then = fn (int $minutes): string => now()->subMinutes($minutes)->format('Y-m-d H:i:s');
DB::statement('create table versions_changes (id integer primary key, server_id int, status text, tick int, updated_at text, created_at text)');
$row = fn (string $status, int $ago) => DB::table('versions_changes')->insert(['server_id' => 1, 'status' => $status, 'tick' => 0, 'updated_at' => $then($ago), 'created_at' => $then($ago)]);

$row('done', 60);
$is('nothing waits: it is not started, after one question', [false, 1, 0], $ask(fn () => Versions\Work::waits()));
$row('running', 1);
$is('one that goes on by itself is left alone', [false, 1, 0], $ask(fn () => Versions\Work::waits()));
$row('running', 10);
$is('one that got lost, as after a restart: it is started', true, Versions\Work::waits());
$is('and the change is queued again', 1, $ask(fn () => Versions\Work::wake())[2]);
$is('and not a second time the next minute', false, Versions\Work::waits());
$is('the scheduler asks it', 1, preg_match('/Work::wake\(\.\.\.\)\)->everyMinute\(\)->when\(Work::waits\(\.\.\.\)\)/', (string) file_get_contents(dirname(__DIR__).'/php/VersionsProvider.php')));
// One worker at a time, and after a killed one it goes on within minutes, not after the longest time a step may take.
Illuminate\Support\Facades\Cache::setDefaultDriver('array');
$later = fn (int $seconds) => Illuminate\Support\Carbon::setTestNow(now()->addSeconds($seconds));
$is('one at a time', [true, false], [Versions\Turn::take(7), Versions\Turn::take(7)]);
$later(200);
$is('after a killed worker the next one gets it', true, Versions\Turn::take(7));
foreach ([100, 100, 100, 100] as $seconds) { $later($seconds); Versions\Turn::beat(); }
$is('but not while there are signs of life', false, Versions\Turn::take(7));
$is('nor while the node may still be packing', false, Versions\Turn::node(function () use ($later): bool { $later(900); return Versions\Turn::take(7); }));
$later(200);
$is('and then it is short again', true, Versions\Turn::take(7));
Illuminate\Support\Facades\Cache::put('versions:turn:7', 'another one', 100);
$later(30);
$is('who has lost it stops', 'stopped', (function (): string { try { Versions\Turn::beat(); } catch (Versions\Overtaken) { return 'stopped'; } return 'went on'; })());
Versions\Turn::leave();
$is('and takes it from nobody', 'another one', Illuminate\Support\Facades\Cache::get('versions:turn:7'));
Illuminate\Support\Carbon::setTestNow();
DB::statement('drop table versions_changes');
$is('without its table: nothing, and no fault', false, Versions\Work::waits());

echo "$asked asked, $wrong wrong\n";
exit($wrong ? 1 : 0);
