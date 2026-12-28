<?php

declare(strict_types=1);

namespace Versions;

use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;
use Pterodactyl\Services\Extensions\ExtensionRepository;

/** The extension Market, when it is there and new enough: it knows which plugins and mods fit which version. Without it Versions only counts them. */
final class Shop
{
    /** @return 'yes'|'old'|'none' */
    public static function there(): string
    {
        if (! app(ExtensionRepository::class)->enabled()->has('market') || ! class_exists(\Market\Change::class)) {
            return 'none';
        }

        return class_exists(\Market\Ahead::class) && \Market\Ahead::CONTRACT >= 1 ? 'yes' : 'old';
    }

    /** @return array{there: string, files: list<array<string, mixed>>, may: bool} */
    public static function fits(Server $server, User $user, string $software, string $version): array
    {
        $there = self::there();
        if ($there !== 'yes') {
            return ['there' => $there, 'files' => [], 'may' => false];
        }
        if (! $user->can('ext.market.view', $server) || ! $user->can('file.read', $server)) {
            return ['there' => 'right', 'files' => [], 'may' => false];
        }

        return ['there' => 'yes'] + \Market\Ahead::of($server, $user, $software, $version);
    }
}
