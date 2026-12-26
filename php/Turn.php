<?php

declare(strict_types=1);

namespace Versions;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Only one worker at a time has a change in hand. It says again and again that it still does, so that a change whose worker was killed goes on
 * after minutes. Only where the node packs or unpacks is it held for as long as that can take: the node goes on with it also when nobody waits.
 */
final class Turn
{
    /** Longer than the longest quiet moment between two signs of life. */
    private const int SHORT = 180;

    /** The panel waits fifteen minutes for the node to pack or unpack. */
    private const int NODE = 960;

    private const int EVERY = 20;

    /** @var array{key: string, token: string, at: int}|null */
    private static ?array $mine = null;

    public static function take(int $change): bool
    {
        $mine = ['key' => "versions:turn:$change", 'token' => Str::random(32), 'at' => now()->getTimestamp()];
        if (! Cache::add($mine['key'], $mine['token'], self::short())) {
            return false;
        }
        self::$mine = $mine;

        return true;
    }

    /** Still at work. Outside of a change it does nothing. */
    public static function beat(): void
    {
        if (self::$mine !== null && now()->getTimestamp() - self::$mine['at'] >= self::EVERY) {
            self::hold(self::short());
        }
    }

    /**
     * @template T
     *
     * @param  callable(): T  $do
     * @return T
     */
    public static function node(callable $do): mixed
    {
        self::hold(self::NODE);
        $done = $do();
        self::hold(self::short());

        return $done;
    }

    public static function leave(): void
    {
        if (self::$mine !== null && Cache::get(self::$mine['key']) === self::$mine['token']) {
            Cache::forget(self::$mine['key']);
        }
        self::$mine = null;
    }

    private static function hold(int $seconds): void
    {
        if (self::$mine === null) {
            return;
        }
        throw_if(Cache::get(self::$mine['key']) !== self::$mine['token'], Overtaken::class);
        Cache::put(self::$mine['key'], self::$mine['token'], $seconds);
        self::$mine['at'] = now()->getTimestamp();
    }

    private static function short(): int
    {
        return max(self::SHORT, 60 + 2 * (int) config('pterodactyl.guzzle.timeout'));
    }
}
