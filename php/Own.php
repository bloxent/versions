<?php

declare(strict_types=1);

namespace Versions;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

/**
 * Server software the owner of the panel has added: a name, and for every version an address, a sum and the Java it needs. Only administrators write here.
 *
 * @property int $id
 * @property string $name
 * @property 'game'|'proxy' $kind
 * @property list<string> $loads
 * @property bool $eula
 * @property bool $offered
 * @property list<array{id: string, url: string, sum: string, java: int, early: bool}> $versions
 */
final class Own extends Model
{
    public const int MOST = 40;

    private const string KEY = 'versions:own';

    protected $table = 'versions_own';

    protected $guarded = [];

    protected $casts = ['loads' => 'array', 'versions' => 'array', 'eula' => 'boolean', 'offered' => 'boolean'];

    protected static function booted(): void
    {
        self::saved(self::fresher(...));
        self::deleted(self::fresher(...));
    }

    public static function fresher(): void
    {
        Cache::forget(self::KEY);
        app()->forgetInstance(self::KEY);
    }

    /**
     * Looked up once for one answer or one job. Written like the list in Software.
     *
     * @return array<string, array{name: string, kind: string, loads: list<string>, way: string, eula: bool, offered: bool, versions: list<array<string, mixed>>}>
     */
    public static function known(): array
    {
        if (! app()->bound(self::KEY)) {
            app()->scoped(self::KEY, fn (): \ArrayObject => new \ArrayObject(self::read()));
        }

        return app(self::KEY)->getArrayCopy();
    }

    /** @return array<string, array<string, mixed>> */
    private static function read(): array
    {
        try {
            return Cache::remember(self::KEY, 86400, fn (): array => self::query()->orderBy('name')->get()->mapWithKeys(fn (self $one): array => ["own$one->id" => [
                'name' => $one->name, 'kind' => $one->kind, 'loads' => $one->loads, 'way' => 'jar', 'eula' => $one->eula, 'offered' => $one->offered, 'versions' => $one->versions,
            ]])->all());
        } catch (QueryException) {
            return []; // The table comes with the update, a moment after the code.
        }
    }

    /** @return list<string> */
    public static function offered(): array
    {
        return array_map(strval(...), array_keys(array_filter(self::known(), fn (array $one): bool => $one['offered'])));
    }

    /** @return list<array{id: string, stable: bool, java: int|null}> in the order the owner gave them */
    public static function versions(string $software): array
    {
        return array_map(fn (array $one): array => ['id' => $one['id'], 'stable' => ! $one['early'], 'java' => $one['java']], self::known()[$software]['versions'] ?? []);
    }

    /** @return list<array<string, mixed>> */
    public static function builds(string $software, string $version): array
    {
        $one = array_find(self::known()[$software]['versions'] ?? [], fn (array $one): bool => $one['id'] === $version);

        return $one === null ? [] : [['id' => $version, 'at' => null, 'channel' => $one['early'] ? 'beta' : 'stable', 'changes' => []]];
    }

    /** @return array{url: string, size: null, algo: string, hash: string} */
    public static function file(string $software, string $version): array
    {
        $one = array_find(self::known()[$software]['versions'] ?? [], fn (array $one): bool => $one['id'] === $version) ?? throw new Refused('gone');

        return ['url' => $one['url'], 'size' => null, 'algo' => 'sha256', 'hash' => $one['sum']];
    }

    /** What a file is by its sum. A build of the owner's often calls itself by the name of what it was made from. @return array{software: string, name: string, version: string, build: string}|null */
    public static function bySum(string $sum): ?array
    {
        foreach (self::known() as $id => $one) {
            foreach ($one['versions'] as $version) {
                if (hash_equals($version['sum'], $sum)) {
                    return ['software' => (string) $id, 'name' => $one['name'], 'version' => $version['id'], 'build' => $version['id']];
                }
            }
        }

        return null;
    }

    /** Only a plain address with a name. Where that name leads is looked at by Outside, for every hop. */
    public static function allowed(string $url): void
    {
        throw_unless(self::isAddress($url), RuntimeException::class, 'This is no address a server file can come from.');
    }

    public static function isAddress(string $url): bool
    {
        $parts = parse_url($url);

        return is_array($parts) && ($parts['scheme'] ?? '') === 'https' && ! isset($parts['port']) && ! isset($parts['user']) && ! isset($parts['pass'])
            && preg_match('/^(?=.{4,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{0,61}[a-z0-9]$/iD', $parts['host'] ?? '') === 1 && preg_match('/[\s\x00-\x1f\\\\]/', $url) !== 1;
    }
}
