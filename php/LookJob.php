<?php

declare(strict_types=1);

namespace Versions;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Once a day: which servers run something there is a newer finished build of? It reads our own table and the lists of the makers, and asks no node
 * and no server. The answer is a small mark in the menu.
 */
final class LookJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $timeout = 120;

    public int $tries = 1;

    public int $uniqueFor = 3600;

    /** Asked by the planner: switched on, and there is a server we know something about. */
    public static function wanted(): bool
    {
        try {
            return (bool) Begin::setting('look', true) && Change::query()->where('status', 'done')->exists();
        } catch (QueryException) {
            return false;
        }
    }

    public function handle(Sources $sources): void
    {
        $end = time() + 90;
        $newer = new Newer($sources);
        $answers = [];
        Change::query()->whereIn('id', Change::query()->selectRaw('max(id)')->where('status', 'done')->groupBy('server_id'))->select(['id', 'server_id', 'to'])->chunkById(200, function ($changes) use ($newer, $end, &$answers): ?bool {
            foreach ($changes as $change) {
                $to = $change->to;
                if (! isset($to['software'], $to['version'], $to['build']) || Software::find($to['software']) === null) {
                    continue;
                }
                $key = "$to[software] $to[version] $to[build]";
                if (! array_key_exists($key, $answers)) {
                    if (time() > $end) {
                        return false; // The rest keeps the answer of yesterday.
                    }
                    $answers[$key] = rescue(fn (): bool => $newer->than($to['software'], $to['version'], $to['build'])['build'] !== null, null, false);
                }
                $answers[$key] === null || Newer::keep($change->server_id, $answers[$key]);
            }

            return null;
        });
    }
}
